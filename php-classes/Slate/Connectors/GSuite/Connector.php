<?php

namespace Slate\Connectors\GSuite;

use Slate;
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
        if (!API::$clientEmail || !API::$privateKey || !API::$domain || !API::$adminUser) {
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
     * Get what Google's API can find a person's account by: the ID recorded
     * when the account was matched, or else their email address at the domain
     *
     * @return string|null
     */
    protected static function getGoogleUserKey(IPerson $Person)
    {
        $Mapping = Mapping::getByWhere([
            'ContextClass' => $Person->getRootClass(),
            'ContextID' => $Person->ID,
            'Connector' => static::getConnectorId(),
            'ExternalKey' => 'user[id]'
        ]);

        if ($Mapping && $Mapping->ExternalIdentifier) {
            return (string)$Mapping->ExternalIdentifier;
        }

        $DomainEmailPoint = API::getDomainEmail($Person);

        return $DomainEmailPoint ? (string)$DomainEmailPoint->address : null;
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
