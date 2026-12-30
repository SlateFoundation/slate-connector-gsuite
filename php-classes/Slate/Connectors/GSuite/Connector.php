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
     * Sign a person out of their Google account when their Slate account is locked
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
            $userKey = static::getGoogleUserKey($Person);

            if (!$userKey) {
                return [
                    'connector' => 'Google',
                    'success' => false,
                    'message' => 'No Google account is known for this person, so none was signed out.'
                ];
            }

            API::signOutUser($userKey);
        } catch (\Throwable $e) {
            Logger::getLogger()->error('Could not sign a locked person out of Google', [
                'exceptionClass' => get_class($e),
                'exceptionMessage' => $e->getMessage()
            ]);

            return [
                'connector' => 'Google',
                'success' => false,
                'message' => 'The Google account could not be signed out: ' . $e->getMessage()
            ];
        }

        return [
            'connector' => 'Google',
            'success' => true,
            'message' => 'The Google account was signed out everywhere.'
        ];
    }

    /**
     * Give a person's Google account a random password that nobody sees when
     * their Slate account is locked. Kept apart from onAccountLocked so that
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
            $userKey = static::getGooglePasswordUserKey($Person);

            if (!$userKey) {
                return [
                    'connector' => 'Google password',
                    'success' => false,
                    'message' => 'No Google account is linked to this person, so no Google password was changed.'
                ];
            }

            // Wait for a password that is on its way to Google, so that this
            // one lands last. Go ahead regardless if that takes too long.
            $hasMutex = static::acquirePasswordMutex($Person->ID, API::$passwordTimeout + 5);

            API::setUserPassword($userKey, bin2hex(random_bytes(32)));
        } catch (\Throwable $e) {
            static::logPasswordFailure('Could not replace the Google password of a locked person', $Person->ID, $e);

            return [
                'connector' => 'Google password',
                'success' => false,
                'message' => 'Google did not confirm that the password was replaced: ' . $e->getMessage()
            ];
        } finally {
            if ($hasMutex) {
                static::releasePasswordMutex($Person->ID);
            }
        }

        return [
            'connector' => 'Google password',
            'success' => true,
            'message' => 'The Google password was replaced with a random one. It stays that way until the person sets a new password in Slate.'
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

        if (!$userKey = static::getGooglePasswordUserKey($User)) {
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

        if (!static::acquirePasswordMutex($User->ID, API::$passwordTimeout + 5)) {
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

            API::setUserPassword($userKey, static::$pendingPasswords[$key]['password']);
        } finally {
            static::releasePasswordMutex($User->ID);
        }

        Logger::getLogger()->info('Set a Google password to the one set in Slate', [
            'personId' => $User->ID
        ]);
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
     * Get what Google's API can find a person's account by: the ID recorded
     * when the account was matched, or else their email address at the domain
     *
     * @return string|null
     */
    protected static function getGoogleUserKey(IPerson $Person)
    {
        if ($mappedId = static::getMappedGoogleId($Person)) {
            return $mappedId;
        }

        $DomainEmailPoint = API::getDomainEmail($Person);

        return $DomainEmailPoint ? (string)$DomainEmailPoint->address : null;
    }

    /**
     * Like getGoogleUserKey, but goes by email address only if the site has
     * decided that those can be trusted for setting a password
     *
     * @return string|null
     */
    protected static function getGooglePasswordUserKey(IPerson $Person)
    {
        return static::$pushPasswordsByEmail
            ? static::getGoogleUserKey($Person)
            : static::getMappedGoogleId($Person);
    }

    /**
     * Get the Google ID a person is linked to, by their newest link if they
     * have several
     *
     * @return string|null
     */
    protected static function getMappedGoogleId(IPerson $Person)
    {
        $Mappings = static::getGoogleMappings($Person);
        $Mapping = reset($Mappings);

        return $Mapping && $Mapping->ExternalIdentifier ? (string)$Mapping->ExternalIdentifier : null;
    }

    /**
     * Get all links between a person and Google accounts, newest first
     *
     * @return Mapping[]
     */
    protected static function getGoogleMappings(IPerson $Person)
    {
        return Mapping::getAllByWhere([
            'ContextClass' => $Person->getRootClass(),
            'ContextID' => $Person->ID,
            'Connector' => static::getConnectorId(),
            'ExternalKey' => 'user[id]'
        ], [
            'order' => ['ID' => 'DESC']
        ]);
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

        // every mapping would look stale
        if (!$googleUsers) {
            $Job->error('Stopped without changing anything, because Google Workspace returned no users');
            return $results;
        }


        // iterate over Slate users
        $slateUsers = [];
        $slateOnlyUsers = [];

        // nobody whose Slate login is off gets a Google account, or has theirs changed or mapped
        foreach (User::getAllByWhere('Username IS NOT NULL AND AccountLevel NOT IN ("Disabled", "Contact")') AS $User) {
            $slateUsers[] = $User->Username;
            $googleUser = null;
            $results['analyzed']['local']++;


            // look for an email address contact point @ the domain
            $DomainEmailPoint = API::getDomainEmail($User);

            // try to match existing remote user by mapped id
            $Mappings = static::getGoogleMappings($User);
            $LiveMapping = null;

            foreach ($Mappings AS $Mapping) {
                if (array_key_exists((string)$Mapping->ExternalIdentifier, $googleIds)) {
                    $LiveMapping = $Mapping;
                    $googleUser = $googleUsers[$googleIds[$Mapping->ExternalIdentifier]];
                    break;
                }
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
                if (!$Mappings) {
                    $Job->notice('Mapping external identifier {googleId} to user {username}', [
                        'googleId' => $googleUser['id'],
                        'username' => $User->Username
                    ]);
                    $results['mapping']['saved-from-match']++;

                    Mapping::create([
                        'Context' => $User,
                        'Source' => 'matching',
                        'Connector' => static::getConnectorId(),
                        'ExternalKey' => 'user[id]',
                        'ExternalIdentifier' => $googleUser['id']
                    ], !$pretend);
                } else {
                    static::cleanGoogleMappings($Job, $User, $Mappings, $LiveMapping, $googleUser['id'], 'matching', $googleIds, $results, $pretend);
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

                if ($Mappings) {
                    static::cleanGoogleMappings($Job, $User, $Mappings, null, null, 'creation', $googleIds, $results, $pretend);
                }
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

                    if (!$Mappings) {
                        $results['mapping']['saved-from-create']++;

                        Mapping::create([
                            'Context' => $User,
                            'Source' => 'creation',
                            'Connector' => static::getConnectorId(),
                            'ExternalKey' => 'user[id]',
                            'ExternalIdentifier' => $googleResponse['id']
                        ], true);
                    } elseif (!empty($googleResponse['id'])) {
                        static::cleanGoogleMappings($Job, $User, $Mappings, null, $googleResponse['id'], 'creation', $googleIds, $results, $pretend);
                    }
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

    /**
     * Leave a person who already has mappings with a single one, to the Google
     * account that was found or created for them
     *
     * @param Mapping[] $Mappings all of the person's, newest first
     * @param Mapping|null $LiveMapping the one to keep, or null to point the newest at $googleId
     * @param string|null $googleId null if the account would only be created without $pretend
     * @param string $source how the account was found, for a mapping that is replaced
     * @param array $googleIds existing accounts, by Google ID
     */
    protected static function cleanGoogleMappings(
        IJob $Job,
        User $User,
        array $Mappings,
        ?Mapping $LiveMapping,
        $googleId,
        $source,
        array $googleIds,
        array &$results,
        $pretend
    ) {
        $KeptMapping = $LiveMapping ?: reset($Mappings);

        if (!$LiveMapping) {
            // a Google account can only be mapped once, and taking it from
            // someone else needs a person to look
            $OtherMapping = $googleId ? Mapping::getByWhere([
                'Connector' => static::getConnectorId(),
                'ExternalKey' => 'user[id]',
                'ExternalIdentifier' => $googleId
            ]) : null;

            if ($OtherMapping) {
                $Job->warning('Not replacing stale mapping of user {username}, because Google id {googleId} is already mapped to {contextClass} #{contextId}', [
                    'username' => $User->Username,
                    'googleId' => $googleId,
                    'contextClass' => $OtherMapping->ContextClass,
                    'contextId' => $OtherMapping->ContextID
                ]);
                $results['mapping']['kept-stale-conflict']++;
                return;
            }

            $Job->notice('Replacing stale mapping of user {username} from Google id {oldGoogleId} to {googleId}', [
                'username' => $User->Username,
                'oldGoogleId' => $KeptMapping->ExternalIdentifier,
                'googleId' => $googleId ?: '(new account)'
            ]);
            $results['mapping'][$source == 'creation' ? 'replaced-from-create' : 'replaced-from-match']++;

            if (!$pretend) {
                $KeptMapping->Source = $source;
                $KeptMapping->ExternalIdentifier = $googleId;
                $KeptMapping->save();
            }
        }

        foreach ($Mappings AS $Mapping) {
            if ($Mapping === $KeptMapping) {
                continue;
            }

            if (array_key_exists((string)$Mapping->ExternalIdentifier, $googleIds)) {
                $Job->warning('User {username} is also mapped to existing Google id {googleId}, check which account is theirs', [
                    'username' => $User->Username,
                    'googleId' => $Mapping->ExternalIdentifier
                ]);
                $results['mapping']['kept-extra-live']++;
                continue;
            }

            $Job->notice('Removing stale mapping of user {username} to Google id {googleId}', [
                'username' => $User->Username,
                'googleId' => $Mapping->ExternalIdentifier
            ]);
            $results['mapping']['removed-stale']++;

            if (!$pretend) {
                $Mapping->destroy();
            }
        }
    }
}
