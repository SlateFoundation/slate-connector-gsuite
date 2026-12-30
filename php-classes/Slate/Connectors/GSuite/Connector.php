<?php

namespace Slate\Connectors\GSuite;

use DB;
use Slate;
use Slate\People\AccountLock\AccountLocker;
use Emergence\Connectors\AbstractConnector;
use Emergence\Connectors\IJob;
use Emergence\Connectors\ISynchronize;
use Emergence\Connectors\Mapping;
use Emergence\KeyedDiff;
use Emergence\Logger;
use Emergence\People\IPerson;
use Emergence\People\User;
use Emergence\People\ContactPoint\Email AS EmailContactPoint;
use Psr\Log\LogLevel;
use Emergence\Util\Data AS DataUtil;


class Connector extends AbstractConnector implements ISynchronize
{
    public static $title = 'GSuite';
    public static $connectorId = 'gsuite';

    /**
     * Give people's Google accounts the passwords they set in Slate, and a
     * random password while their Slate account is locked
     */
    public static $pushPasswords = false;

    /**
     * Also do so for people whose Google account has not been mapped, finding
     * it by their email address at the domain.
     *
     * Only safe where people cannot change their own email address in Slate:
     * someone who can may enter another person's address, and would then set
     * the password of that person's Google account.
     */
    public static $pushPasswordsByEmail = false;

    /**
     * Requests in a row that Google may leave unanswered before the rest of a
     * batch is given up
     */
    public static $maxPasswordTimeouts = 3;

    /**
     * Passwords set during this request, by object id of the user. Memory only.
     */
    protected static $pendingPasswords = [];


    // event handlers

    /**
     * Sign a person out of every Google account linked to them when their
     * Slate account is locked
     *
     * Always reports a failure by returning it, because throwing would keep
     * other connectors from being told about the lock.
     *
     * @return array|null outcome, or null when the connector is not configured
     */
    public static function onAccountLocked(IPerson $Person)
    {
        if (!static::isConfigured()) {
            return null;
        }

        try {
            $userKeys = static::getGoogleUserKeys($Person);

            if (!$userKeys) {
                return [
                    'connector' => 'Google',
                    'success' => false,
                    'message' => 'No Google account is known for this person, so none was signed out.'
                ];
            }

            // without this, no account can be signed out
            API::getAccessToken(API::USER_SECURITY_SCOPE);

            $outcome = static::forEachAccount($userKeys, API::$signOutTimeout, function ($userKey, $timeout) {
                API::signOutUser($userKey, $timeout);
            });
            static::logMissingAccounts($Person->ID, $outcome);

            if ($outcome['failure']) {
                throw $outcome['failure'];
            }
        } catch (\Throwable $e) {
            Logger::getLogger()->error('Could not sign a locked person out of Google', [
                'personId' => $Person->ID,
                'exceptionClass' => get_class($e),
                'exceptionMessage' => $e->getMessage()
            ]);

            return [
                'connector' => 'Google',
                'success' => false,
                'message' => (
                    count($userKeys ?? []) > 1
                    ? 'Not every Google account linked to this person was signed out: '
                    : 'The Google account could not be signed out: '
                ) . $e->getMessage()
            ];
        }

        return [
            'connector' => 'Google',
            'success' => true,
            'message' => (
                $outcome['succeeded'] > 1
                ? "{$outcome['succeeded']} Google accounts linked to this person were signed out everywhere."
                : 'The Google account was signed out everywhere.'
            ) . static::describeMissingAccounts($outcome)
        ];
    }

    /**
     * Give every Google account linked to a person a random password that
     * nobody sees when their Slate account is locked. Kept apart from onAccountLocked so that
     * each succeeds, fails and is reported on its own.
     *
     * @return array|null outcome, or null when turned off or not configured
     */
    public static function onAccountLockedSetPassword(IPerson $Person)
    {
        if (!static::$pushPasswords || !static::isConfigured()) {
            return null;
        }

        $hasMutex = false;

        try {
            $userKeys = static::getGooglePasswordUserKeys($Person);

            if (!$userKeys) {
                return [
                    'connector' => 'Google password',
                    'success' => false,
                    'message' => 'No Google account is linked to this person, so no Google password was changed.'
                ];
            }

            // without this, no password can be set
            API::getAccessToken(API::USER_SCOPE);

            // Wait for a password that is on its way to Google, so that this
            // one lands last. Go ahead regardless if that takes too long.
            $hasMutex = static::acquirePasswordMutex($Person->ID, static::getTimeLimit($userKeys, API::$passwordTimeout) + 5);

            $outcome = static::forEachAccount($userKeys, API::$passwordTimeout, function ($userKey, $timeout) {
                API::setUserPassword($userKey, bin2hex(random_bytes(32)), $timeout);
            });
            static::logMissingAccounts($Person->ID, $outcome);

            if ($outcome['failure']) {
                throw $outcome['failure'];
            }
        } catch (\Throwable $e) {
            static::logPasswordFailure('Could not replace the Google password of a locked person', $Person->ID, $e);

            return [
                'connector' => 'Google password',
                'success' => false,
                'message' => (
                    count($userKeys ?? []) > 1
                    ? 'Google did not confirm that the password of every Google account linked to this person was replaced: '
                    : 'Google did not confirm that the password was replaced: '
                ) . $e->getMessage()
            ];
        } finally {
            if ($hasMutex) {
                static::releasePasswordMutex($Person->ID);
            }
        }

        return [
            'connector' => 'Google password',
            'success' => true,
            'message' => (
                $outcome['succeeded'] > 1
                ? "The passwords of {$outcome['succeeded']} Google accounts linked to this person were replaced with random ones. They stay that way until the person sets a new password in Slate."
                : 'The Google password was replaced with a random one. It stays that way until the person sets a new password in Slate.'
            ) . static::describeMissingAccounts($outcome)
        ];
    }

    /**
     * Remember a password that was just set on a user, to be pushed at the
     * end of the request if it was saved by then.
     *
     * Called by User::$onPasswordSet before the user is saved, from a stack
     * that holds the clear password: must not log, throw or call Google.
     */
    public static function onPasswordSet(
        #[\SensitiveParameter]
        $password,
        User $User
    ) {
        if (!static::$pushPasswords || !static::isConfigured()) {
            return;
        }

        $password = (string)$password;

        // logging in with a password that has an old SHA-1 hash stores the
        // same password again with a newer hash, which is not a change
        $originalValues = $User->originalValues;
        $originalHash = isset($originalValues['Password']) ? (string)$originalValues['Password'] : '';

        if ($originalHash !== '' && hash_equals(strtolower($originalHash), sha1($password))) {
            return;
        }

        if (!static::$pendingPasswords) {
            register_shutdown_function(function () {
                // whoever is waiting for the page need not wait for Google
                ignore_user_abort(true);

                if (function_exists('fastcgi_finish_request')) {
                    fastcgi_finish_request();
                }

                static::pushPendingPasswords();
            });
        }

        // a later password for the same user replaces an earlier one
        static::$pendingPasswords[spl_object_id($User)] = [
            'User' => $User,
            'hash' => (string)$User->Password,
            'password' => $password
        ];
    }

    /**
     * Push the passwords set during this request that were really saved
     *
     * Runs once the request is over, because only then is it known whether a
     * password was saved, and whether a lock was lifted: redeeming an unlock
     * code saves the new password before it lifts the lock.
     *
     * No method that logs may take a password as an argument, because the
     * logger writes the arguments of its callers.
     */
    public static function pushPendingPasswords()
    {
        $timeouts = 0;

        while (static::$pendingPasswords) {
            $key = array_key_first(static::$pendingPasswords);

            try {
                static::pushPendingPassword($key);
                $timeouts = 0;
            } catch (\Throwable $e) {
                static::logPasswordFailure(
                    'Could not set a Google password to the one set in Slate',
                    static::$pendingPasswords[$key]['User']->ID,
                    $e
                );

                // an answer from Google carries its HTTP status as the code
                $timeouts = $e->getCode() ? 0 : $timeouts + 1;
            }

            unset(static::$pendingPasswords[$key]);

            if ($timeouts >= static::$maxPasswordTimeouts && static::$pendingPasswords) {
                Logger::getLogger()->error('Gave up setting Google passwords, because Google cannot be reached', [
                    'personIds' => array_values(array_map(function ($pending) {
                        return $pending['User']->ID;
                    }, static::$pendingPasswords))
                ]);

                static::$pendingPasswords = [];
            }
        }
    }

    protected static function pushPendingPassword($key)
    {
        $User = static::$pendingPasswords[$key]['User'];

        if (!static::isPendingPasswordSaved($key)) {
            return;
        }

        if (!$userKeys = static::getGooglePasswordUserKeys($User)) {
            Logger::getLogger()->info('Did not push a password to Google, because no Google account is linked', [
                'personId' => $User->ID
            ]);
            return;
        }

        // Slate has refused these already, unless it is a version without
        // PasswordRequirements
        if (!preg_match('/^[\x20-\x7E]{8,100}$/D', static::$pendingPasswords[$key]['password'])) {
            throw new \UnexpectedValueException('Google only accepts passwords of 8 to 100 ASCII characters', 400);
        }

        // get this from Google before others have to wait for the mutex
        API::getAccessToken(API::USER_SCOPE);

        if (!static::acquirePasswordMutex($User->ID, static::getTimeLimit($userKeys, API::$passwordTimeout) + 5)) {
            throw new \RuntimeException('Another request is changing the password', 409);
        }

        try {
            // a lock or another change may have come in since
            if (!static::isPendingPasswordSaved($key)) {
                return;
            }

            if (class_exists(AccountLocker::class) && AccountLocker::isLocked((int)$User->ID)) {
                Logger::getLogger()->info('Did not push a password to Google, because the account is locked', [
                    'personId' => $User->ID
                ]);
                return;
            }

            $outcome = static::forEachAccount($userKeys, API::$passwordTimeout, function ($userKey, $timeout) use ($key) {
                API::setUserPassword($userKey, static::$pendingPasswords[$key]['password'], $timeout);
            });
        } finally {
            static::releasePasswordMutex($User->ID);
        }

        static::logMissingAccounts($User->ID, $outcome);

        if ($outcome['failure']) {
            throw $outcome['failure'];
        }

        Logger::getLogger()->info('Set a Google password to the one set in Slate', [
            'personId' => $User->ID,
            'accounts' => $outcome['succeeded']
        ]);
    }

    /**
     * Do something with each of a person's Google accounts, whatever happens
     * with the others.
     *
     * An account that Google does not know is no failure if another one
     * succeeded: people keep the mappings of accounts that were deleted.
     *
     * The first account gets the full timeout. The others share what is left
     * of the time limit, so that more accounts do not mean a longer wait.
     *
     * @param string[] $userKeys
     * @param int $timeout for one account, in seconds
     * @param \Closure $action takes a user key and a timeout; must not hold a password, which a debugger or logger could print
     *
     * @return array numbers of accounts that succeeded and are missing, and failure: a Throwable or null
     */
    protected static function forEachAccount(array $userKeys, $timeout, \Closure $action)
    {
        $deadline = microtime(true) + static::getTimeLimit($userKeys, $timeout);
        $succeeded = 0;
        $missing = [];
        $failures = [];

        foreach (array_values($userKeys) as $i => $userKey) {
            $secondsLeft = $deadline - microtime(true);

            if ($i > 0 && $secondsLeft < 1) {
                $failures[] = new \RuntimeException('Google took too long to get to every account');
                continue;
            }

            try {
                $action($userKey, $i === 0 ? $timeout : (int)min($timeout, max(1, $secondsLeft / (count($userKeys) - $i))));
                $succeeded++;
            } catch (\Throwable $e) {
                if ($e->getCode() === 404) {
                    $missing[] = $e;
                } else {
                    $failures[] = $e;
                }
            }
        }

        $failure = null;

        if ($failures || !$succeeded) {
            $errors = array_merge($failures, $missing);
            $failure = $errors[0];

            if (count($userKeys) > 1) {
                $failure = new \RuntimeException(
                    sprintf(
                        '%u of %u accounts succeeded, %u failed and %u were not found. %s',
                        $succeeded,
                        count($userKeys),
                        count($failures),
                        count($missing),
                        implode('; ', array_unique(array_map(function ($e) {
                            return $e->getMessage();
                        }, $errors)))
                    ),
                    // no code means no answer from Google, for any of them
                    $succeeded ? 207 : max(array_map(function ($e) {
                        return (int)$e->getCode();
                    }, $errors))
                );
            }
        }

        return [
            'succeeded' => $succeeded,
            'missing' => count($missing),
            'failure' => $failure
        ];
    }

    /**
     * The longest that forEachAccount may take, in seconds
     */
    protected static function getTimeLimit(array $userKeys, $timeout)
    {
        return count($userKeys) > 1 ? $timeout * 2 : $timeout;
    }

    /**
     * A failure says this itself
     */
    protected static function logMissingAccounts($personId, array $outcome)
    {
        if ($outcome['missing'] && !$outcome['failure']) {
            Logger::getLogger()->warning('Google does not know every account that is linked to a person', [
                'personId' => $personId,
                'found' => $outcome['succeeded'],
                'missing' => $outcome['missing']
            ]);
        }
    }

    protected static function describeMissingAccounts(array $outcome)
    {
        return $outcome['missing']
            ? " Google no longer knows {$outcome['missing']} other linked account" . ($outcome['missing'] > 1 ? 's.' : '.')
            : '';
    }

    /**
     * Whether the database holds the very hash that was made when the
     * password was set. Each hash has its own salt, so this is false if the
     * save failed or never came, and if the password has changed since.
     */
    protected static function isPendingPasswordSaved($key)
    {
        $User = static::$pendingPasswords[$key]['User'];

        return $User->ID && static::$pendingPasswords[$key]['hash'] === DB::oneValue(
            'SELECT Password FROM `%s` WHERE ID = %u',
            [User::$tableName, $User->ID]
        );
    }

    /**
     * One change of a person's Google password at a time, so that a lock and
     * a new password in parallel requests cannot reach Google in the wrong order
     */
    protected static function acquirePasswordMutex($personId, $timeout)
    {
        return '1' === (string)DB::oneValue(sprintf(
            'SELECT GET_LOCK(SHA1(CONCAT(DATABASE(), "/gsuite-password/", %u)), %u)',
            $personId,
            $timeout
        ));
    }

    protected static function releasePasswordMutex($personId)
    {
        DB::oneValue(sprintf(
            'SELECT RELEASE_LOCK(SHA1(CONCAT(DATABASE(), "/gsuite-password/", %u)))',
            $personId
        ));
    }

    /**
     * Log a failure without the exception itself, whose trace holds arguments
     */
    protected static function logPasswordFailure($message, $personId, \Throwable $e)
    {
        Logger::getLogger()->error($message, [
            'personId' => $personId,
            'exceptionClass' => get_class($e),
            'exceptionMessage' => $e->getMessage()
        ]);
    }

    /**
     * What Slate has to ask of a new password so that Google takes it too,
     * for Slate\People\PasswordRequirements: Google's documented limits, as
     * far as they can be checked here
     *
     * @see https://developers.google.com/workspace/admin/directory/reference/rest/v1/users
     * @see https://support.google.com/accounts/answer/32040
     */
    public static function getPasswordRequirements()
    {
        if (!static::$pushPasswords) {
            return null;
        }

        return [
            'minLength' => 8,
            'maxLength' => 100,
            'asciiOnly' => true,
            'noOuterSpaces' => true
        ];
    }

    protected static function isConfigured()
    {
        return API::$clientEmail && API::$privateKey && API::$domain && API::$adminUser;
    }

    /**
     * Get what Google's API can find a person's accounts by: the IDs recorded
     * when accounts were matched or created, or else their email address at
     * the domain
     *
     * @return string[]
     */
    protected static function getGoogleUserKeys(IPerson $Person)
    {
        if ($mappedIds = static::getMappedGoogleIds($Person)) {
            return $mappedIds;
        }

        $DomainEmailPoint = API::getDomainEmail($Person);

        return $DomainEmailPoint ? [(string)$DomainEmailPoint->address] : [];
    }

    /**
     * Like getGoogleUserKeys, but goes by email address only if the site has
     * decided that those can be trusted for setting a password
     *
     * @return string[]
     */
    protected static function getGooglePasswordUserKeys(IPerson $Person)
    {
        return static::$pushPasswordsByEmail
            ? static::getGoogleUserKeys($Person)
            : static::getMappedGoogleIds($Person);
    }

    /**
     * Newest first. There can be several: when an account is deleted at
     * Google and a new one is made, the old mapping stays.
     *
     * @return string[]
     */
    protected static function getMappedGoogleIds(IPerson $Person)
    {
        $Mappings = Mapping::getAllByWhere([
            'ContextClass' => $Person->getRootClass(),
            'ContextID' => $Person->ID,
            'Connector' => static::getConnectorId(),
            'ExternalKey' => 'user[id]'
        ], [
            'order' => ['ID' => 'DESC']
        ]);

        return array_values(array_filter(array_map(function ($Mapping) {
            return (string)$Mapping->ExternalIdentifier;
        }, $Mappings)));
    }


    // workflow implementations
    protected static function _getJobConfig(array $requestData)
    {
        $config = parent::_getJobConfig($requestData);

        $config['apiToken'] = $requestData['apiToken'];
        $config['pushUsers'] = !empty($requestData['pushUsers']);

        return $config;
    }

    public static function handleRequest($action = null)
    {
        switch ($action ? $action : $action = static::shiftPath()) {
            case 'calendar':
                return RequestHandler::handleRequest();

            default:
                return parent::handleRequest($action);
        }
    }

    public static function synchronize(IJob $Job, $pretend = true)
    {
        if ($Job->Status != 'Pending' && $Job->Status != 'Completed') {
            return static::throwError('Cannot execute job, status is not Pending or Complete');
        }

        if (empty(API::$clientId)) {
            return static::throwError('Cannot execute job, clientId not configured');
        } elseif (empty(API::$clientEmail)) {
            return static::throwError('Cannot execute job, clientEmail not configured');
        } elseif (empty(API::$privateKey)) {
            return static::throwError('Cannot execute job, privateKey not configured');
        } elseif (empty(API::$domain)) {
            return static::throwError('Cannot execute job, domain not configured');
        } elseif (empty(API::$adminUser)) {
            return static::throwError('Cannot execute job, admin user not configured');
        }

        // update job status
        $Job->Status = 'Pending';

        if (!$pretend) {
            $Job->save();
        }


        // init results struct
        $results = [];


        // uncap execution time
        set_time_limit(0);


        // execute tasks based on available spreadsheets
        if (!empty($Job->Config['pushUsers'])) {
            $results['push-users'] = static::pushUsers(
                $Job,
                $pretend
            );
        }


        // save job results
        $Job->Status = 'Completed';
        $Job->Results = $results;

        if (!$pretend) {
            $Job->save();
        }

        return true;
    }


    // task handlers
    public static function pushUsers(IJob $Job, $pretend = true)
    {
        // initialize results
        $results = [];


        // get existing users and map by email address
        $googleUsers = [];
        $googleIds = [];
        $googleEmails = [];

        foreach (API::getAllUsers(['fields' => 'users(id,name,primaryEmail)']) AS $googleUser) {
            $googleUsername = strstr($googleUser['primaryEmail'], '@', true);
            $googleUsers[$googleUsername] = $googleUser;
            $googleIds[$googleUser['id']] = $googleUsername;
            $googleEmails[$googleUser['primaryEmail']] = $googleUsername;
        }

        $Job->notice('Loaded {totalUsers} users from Google Workspace for analysis', [
            'totalUsers' => count($googleUsers)
        ]);
        $results['analyzed']['remote'] = count($googleUsers);


        // iterate over Slate users
        $slateUsers = [];
        $slateOnlyUsers = [];

        foreach (User::getAllByWhere('Username IS NOT NULL AND AccountLevel != "Disabled"') AS $User) {
            $slateUsers[] = $User->Username;
            $googleUser = null;
            $results['analyzed']['local']++;


            // look for an email address contact point @ the domain
            $DomainEmailPoint = API::getDomainEmail($User);

            // try to match existing remote user by mapped id
            $Mapping = Mapping::getByWhere([
                'ContextClass' => $User->getRootClass(),
                'ContextID' => $User->ID,
                'Connector' => static::getConnectorId(),
                'ExternalKey' => 'user[id]'
            ]);

            if ($Mapping && array_key_exists($Mapping->ExternalIdentifier, $googleIds)) {
                $googleUser = $googleUsers[$googleIds[$Mapping->ExternalIdentifier]];
            }


            // try to match existing remote user by username
            if (!$googleUser && array_key_exists($User->Username, $googleUsers)) {
                $googleUser = $googleUsers[$User->Username];
            }


            // try to match existing remote user by email
            if ($DomainEmailPoint && !$googleUser && array_key_exists($DomainEmailPoint->address, $googleEmails)) {
                $googleUser = $googleUsers[$googleEmails[$DomainEmailPoint->address]];
            }


            // update existing remote user
            if ($googleUser) {
                if (!$DomainEmailPoint) {
                    $Job->debug('Cannot update existing remote user {username} because they don\'t have an email contact point matching the domain', [
                        'username' => $User->Username
                    ]);
                    $results['outcome']['skipped']['existing-user-no-domain-email-contact-point']++;
                    continue;
                }


                // compare records and prepare changes
                $changes = new KeyedDiff();

                $givenName = $User->PreferredName ?: $User->FirstName;
                if ($googleUser['name']['givenName'] != $givenName) {
                    $changes->addChange('name.givenName', $givenName, $googleUser['name']['givenName']);
                }

                if ($googleUser['name']['familyName'] != $User->LastName) {
                    $changes->addChange('name.familyName', $User->LastName, $googleUser['name']['familyName']);
                }

                if ($googleUser['primaryEmail'] != $DomainEmailPoint->address) {
                    $changes->addChange('primaryEmail', $DomainEmailPoint->address, $googleUser['primaryEmail']);
                }


                // save matched mapping if an existing one wasn't used to find the local user
                if (!$Mapping) {
                    $Job->notice('Mapping external identifier {googleId} to user {username}', [
                        'googleId' => $googleUser['id'],
                        'username' => $User->Username
                    ]);
                    $results['mapping']['saved-from-match']++;

                    $Mapping = Mapping::create([
                        'Context' => $User,
                        'Source' => 'matching',
                        'Connector' => static::getConnectorId(),
                        'ExternalKey' => 'user[id]',
                        'ExternalIdentifier' => $googleUser['id']
                    ], !$pretend);
                }


                // log and apply changes
                if ($changes->hasChanges()) {
                    if ($pretend) {
                        $Job->notice('Updating user {username}', [
                            'action' => 'update',
                            'changes' => $changes,
                            'username' => $User->Username
                        ]);
                        $results['outcome']['updated']++;
                    } else {
                        try {
                            $googleResponse = API::patchUser(
                                $googleUser['id'],
                                DataUtil::expandDottedKeysToTree($changes->getNewValues())
                            );
                        } catch (\Exception $e) {
                            $Job->error('Failed to update Google user {googleId}: {errorMessage}', [
                                'googleId' => $googleUser['id'],
                                'errorMessage' => $e->getMessage()
                            ]);
                            $results['outcome']['request-failed'][$e->getCode()]++;
                            continue;
                        }

                        if (empty($googleResponse['error'])) {
                            $Job->notice('Updated user {username}', [
                                'action' => 'update',
                                'changes' => $changes,
                                'username' => $User->Username
                            ]);
                            $results['outcome']['updated']++;

                        } else {
                            $Job->error('Failed to update user {username}, received error from Google: {error}', [
                                'username' => $User->Username,
                                'action' => 'update',
                                'changes' => $changes,
                                'error' => $googleResponse['error']
                            ]);
                            $results['outcome']['failed']['api-error'][$googleResponse['error']['message']]++;
                        }
                    }

                } else {
                    $Job->debug('Remote user {username} matches local user', [
                        'username' => $User->Username
                    ]);
                    $results['outcome']['untouched']++;
                }

                $results['matched']['both']++;
                continue;
            }


            // consider creating a new remote user
            $slateOnlyUsers[] = $User->Username;

            $results['matched']['only-local']++;

            if (!$DomainEmailPoint) {
                $Job->debug('Skipping user {username} because they don\'t have an email contact point matching the domain', [
                    'username' => $User->Username
                ]);
                $results['outcome']['skipped']['no-domain-email-contact-point']++;
                continue;
            }


            // proceed with creating a new remote user
            if ($pretend) {
                $Job->notice('Creating user {username}', [
                    'username' => $User->Username
                ]);
                $results['outcome']['created']++;
            } else {
                try {
                    $googleResponse = API::createUser([
                        'name' => [
                            'givenName' => $User->FirstName,
                            'familyName' => $User->LastName
                        ],
                        'password' => User::generatePassword(), // google requires a password, but we won't be storing it
                        'primaryEmail' => $DomainEmailPoint->address
                    ]);
                } catch (\Exception $e) {
                    $Job->error('Failed to create Google user for {username}: {errorMessage}', [
                        'username' => $User->Username,
                        'errorMessage' => $e->getMessage()
                    ]);
                    $results['outcome']['request-failed'][$e->getCode()]++;
                    continue;
                }

                if (empty($googleResponse['error'])) {
                    $Job->notice('Created user {username}, saving mapping to Google id "{googleId}"', [
                        'username' => $User->Username,
                        'googleId' => $googleResponse['id']
                    ]);
                    $results['outcome']['created']++;
                    $results['mapping']['saved-from-create']++;

                    $Mapping = Mapping::create([
                        'Context' => $User,
                        'Source' => 'creation',
                        'Connector' => static::getConnectorId(),
                        'ExternalKey' => 'user[id]',
                        'ExternalIdentifier' => $googleResponse['id']
                    ], true);
                } else {
                    $Job->error('Failed to create user {username}, received error from Google: {error}', [
                        'username' => $User->Username,
                        'error' => $googleResponse['error']
                    ]);
                    $results['outcome']['failed']['api-error'][$googleResponse['error']['message']]++;
                }
            }
        } // end of Slate users loop


        // process extra remote users
        $googleOnlyUsers = array_diff(array_keys($googleUsers), $slateUsers);
        $results['matched']['only-remote'] = count($googleOnlyUsers);

        foreach ($googleOnlyUsers AS $googleUsername) {
            $Job->debug('Ignoring unmatched remote user {googleUsername}', [
                'googleUsername' => $googleUsername
            ]);
        }

        return $results;
    }
}
