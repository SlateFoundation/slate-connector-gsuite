<?php

/**
 * Runs Push Users against a fake Google and a fake database, to check whom it
 * covers and which mappings it leaves: php tests/push-users.php
 *
 * The connector is the real one. Fakes stand in for the framework and for the
 * API class, so nothing leaves the machine.
 */

namespace {
    error_reporting(E_ALL);
    set_error_handler(function ($level, $message, $file, $line) {
        // result counters are not initialized
        if (
            preg_match('/^Undefined array key/', $message)
            && preg_match('/^\s*\$results\[.*\]\+\+;$/', file($file, FILE_IGNORE_NEW_LINES)[$line - 1])
        ) {
            return true;
        }
        throw new \ErrorException($message, 0, $level, $file, $line);
    });

    class World
    {
        public static $users = [];       // in Slate
        public static $googleUsers = [];
        public static $mappings = [];    // ID => row
        public static $writes = 0;       // to mappings
        public static $created = 0;      // Google accounts
        public static $patched = [];     // Google ids
        public static $createFails;      // null, 'exception', 'error' or 'empty'

        public static function reset()
        {
            self::$users = self::$googleUsers = self::$mappings = [];
            self::$writes = self::$created = 0;
            self::$patched = [];
            self::$createFails = null;
        }
    }
}

namespace Emergence {
    class KeyedDiff
    {
        private $values = [];
        public function addChange($key, $new, $old) { $this->values[$key] = $new; }
        public function hasChanges() { return (bool)$this->values; }
        public function getNewValues() { return $this->values; }
    }
}

namespace Emergence\Util {
    class Data
    {
        public static function expandDottedKeysToTree($values) { return $values; }
    }
}

namespace Emergence\Connectors {
    interface IJob {}
    interface ISynchronize {}

    abstract class AbstractConnector
    {
        public static function getConnectorId() { return static::$connectorId; }
    }

    class Mapping
    {
        public $ID;
        public $ContextClass;
        public $ContextID;
        public $Source;
        public $Connector;
        public $ExternalKey;
        public $ExternalIdentifier;

        public static function getAllByWhere($conditions, $options = [])
        {
            $rows = array_filter(\World::$mappings, function ($row) use ($conditions) {
                return array_intersect_key($row, $conditions) == $conditions;
            });
            ksort($rows);

            if (($options['order'] ?? null) === ['ID' => 'DESC']) {
                krsort($rows);
            }

            return array_values(array_map(function ($row) {
                $Mapping = new self();
                foreach ($row as $field => $value) {
                    $Mapping->$field = $value;
                }
                return $Mapping;
            }, $rows));
        }

        public static function getByWhere($conditions, $options = [])
        {
            return static::getAllByWhere($conditions, $options)[0] ?? null;
        }

        public static function create($values, $save = false)
        {
            $Mapping = new self();
            $Mapping->ContextClass = $values['Context']->getRootClass();
            $Mapping->ContextID = $values['Context']->ID;
            unset($values['Context']);
            foreach ($values as $field => $value) {
                $Mapping->$field = $value;
            }
            if ($save) {
                $Mapping->save();
            }
            return $Mapping;
        }

        public function save()
        {
            // the unique key of the table
            foreach (\World::$mappings as $row) {
                if ($row['ID'] != $this->ID && $row['ExternalIdentifier'] === $this->ExternalIdentifier) {
                    throw new \Exception("Duplicate mapping of $this->ExternalIdentifier");
                }
            }
            $this->ID = $this->ID ?: max(array_keys(\World::$mappings) ?: [0]) + 1;
            \World::$mappings[$this->ID] = get_object_vars($this);
            \World::$writes++;
        }

        public function destroy()
        {
            unset(\World::$mappings[$this->ID]);
            \World::$writes++;
            return true;
        }
    }
}

namespace Emergence\People {
    interface IPerson {}

    class User implements IPerson
    {
        public $ID;
        public $Username;
        public $FirstName = 'Some';
        public $LastName = 'One';
        public $PreferredName;
        public $AccountLevel = 'User';
        public $email;

        public static function getRootClass() { return 'Emergence\People\Person'; }

        public static function getAllByWhere($conditions)
        {
            if (!preg_match('/^Username IS NOT NULL AND AccountLevel NOT IN \(("\w+"(?:, "\w+")*)\)$/', $conditions, $matches)) {
                throw new \Exception("Cannot evaluate: $conditions");
            }
            $excludedLevels = json_decode("[$matches[1]]");

            return array_values(array_filter(\World::$users, function ($User) use ($excludedLevels) {
                return $User->Username !== null && !in_array($User->AccountLevel, $excludedLevels, true);
            }));
        }

        public static function generatePassword() { return 'generated'; }
    }
}

namespace Slate\Connectors\GSuite {
    class API
    {
        public static function getAllUsers($params) { return \World::$googleUsers; }
        public static function getDomainEmail($User) { return $User->email ? (object)['address' => $User->email] : null; }

        public static function patchUser($userKey, $data)
        {
            \World::$patched[] = $userKey;
            return [];
        }

        public static function createUser($data)
        {
            if (\World::$createFails === 'exception') {
                throw new \Exception('Entity already exists', 409);
            }
            if (\World::$createFails === 'error') {
                return ['error' => ['message' => 'Not Authorized']];
            }
            if (\World::$createFails === 'empty') {
                return ['id' => ''];
            }
            return ['id' => 'created-' . ++\World::$created];
        }
    }
}

namespace {
    use Emergence\Connectors\IJob;
    use Emergence\Connectors\Mapping;
    use Emergence\People\User;
    use Slate\Connectors\GSuite\Connector;

    require dirname(__DIR__) . '/php-classes/Slate/Connectors/GSuite/Connector.php';

    class Job implements IJob
    {
        public $log = [];

        public function __call($level, $arguments)
        {
            $context = $arguments[1] ?? [];
            $this->log[$level][] = preg_replace_callback('/{(\w+)}/', function ($match) use ($context) {
                return is_scalar($context[$match[1]]) ? $context[$match[1]] : json_encode($context[$match[1]]);
            }, $arguments[0]);
        }

        public function has($level, ...$parts)
        {
            foreach ($this->log[$level] ?? [] as $line) {
                if (!array_filter($parts, function ($part) use ($line) { return strpos($line, $part) === false; })) {
                    return true;
                }
            }
            return false;
        }
    }

    $failures = 0;
    function check($what, $passed)
    {
        global $failures;
        $failures += $passed ? 0 : 1;
        echo $passed ? '  ok    ' : '  FAIL  ', $what, "\n";
    }

    function scenario($name)
    {
        echo "$name\n";
        World::reset();
        google('unrelated', 'unrelated');
    }

    function google($id, $username)
    {
        World::$googleUsers[] = [
            'id' => $id,
            'primaryEmail' => "$username@example.org",
            'name' => ['givenName' => 'Some', 'familyName' => 'One']
        ];
    }

    // someone in Slate, with mappings from oldest to newest
    function person($username, array $googleIds = [], $email = true)
    {
        $User = new User();
        $User->ID = count(World::$users) + 1;
        $User->Username = $username;
        $User->email = $email === true ? "$username@example.org" : $email;
        World::$users[] = $User;

        foreach ($googleIds as $googleId) {
            Mapping::create([
                'Context' => $User,
                'Source' => 'manual',
                'Connector' => 'gsuite',
                'ExternalKey' => 'user[id]',
                'ExternalIdentifier' => $googleId
            ], true);
        }
        World::$writes = 0;

        return $User;
    }

    function push($pretend = false)
    {
        $Job = new Job();
        return [Connector::pushUsers($Job, $pretend), $Job];
    }

    // [mapping id => [Google id, source]]
    function mappings($User)
    {
        return array_map(function ($row) {
            return [$row['ExternalIdentifier'], $row['Source']];
        }, array_filter(World::$mappings, function ($row) use ($User) {
            return $row['ContextID'] === $User->ID;
        }));
    }


    scenario('A mapping to an existing account');
    google('live', 'someone');
    $User = person('someone', ['live']);
    [$results, $Job] = push();
    check('is left alone', !World::$writes && mappings($User) === [1 => ['live', 'manual']] && !isset($results['mapping']));

    scenario('A stale mapping, and an account with the same username');
    google('live', 'someone');
    $User = person('someone', ['stale']);
    [$results, $Job] = push();
    check('is replaced in place', mappings($User) === [1 => ['live', 'matching']]);
    check('is logged and counted', $Job->has('notice', 'someone', 'stale', 'live') && ($results['mapping'] ?? null) === ['replaced-from-match' => 1]);
    push();
    check('is not written again by the next run', World::$writes === 1);

    scenario('A stale mapping, and an account with the same email address');
    google('live', 'mailbox');
    $User = person('someone', ['stale'], 'mailbox@example.org');
    push();
    check('is replaced in place', mappings($User) === [1 => ['live', 'matching']]);

    scenario('A stale mapping, and no account');
    $User = person('someone', ['stale']);
    [$results, $Job] = push();
    check('is replaced with the created account', World::$created === 1 && mappings($User) === [1 => ['created-1', 'creation']]);
    check('is logged and counted', $Job->has('notice', 'someone', 'stale', 'created-1') && ($results['mapping'] ?? null) === ['replaced-from-create' => 1]);

    scenario('Several stale mappings, and no account');
    $User = person('someone', ['stale-1', 'stale-2', 'stale-3']);
    [$results, $Job] = push();
    check('become one', mappings($User) === [3 => ['created-1', 'creation']]);
    check('are logged and counted', $Job->has('notice', 'Removing', 'someone', 'stale-1') && $Job->has('notice', 'Removing', 'someone', 'stale-2')
        && ($results['mapping'] ?? null) === ['replaced-from-create' => 1, 'removed-stale' => 2]);

    scenario('An existing account among stale mappings');
    google('live', 'other-name');
    google('same-username', 'someone');
    $User = person('someone', ['stale-1', 'live', 'stale-2']);
    push();
    check('is used rather than one with the same username, and is the only one kept', !World::$created && mappings($User) === [2 => ['live', 'manual']]);

    scenario('Mappings to two existing accounts');
    google('live-1', 'someone');
    google('live-2', 'someone.new');
    $User = person('someone', ['live-1', 'stale', 'live-2'], 'someone.new@example.org');
    [$results, $Job] = push();
    check('are both kept, without the stale one', mappings($User) === [1 => ['live-1', 'manual'], 3 => ['live-2', 'manual']]);
    check('give a warning about the older', $Job->has('warning', 'someone', 'live-1') && count($Job->log['warning']) === 1);
    check('are counted', ($results['mapping'] ?? null) === ['removed-stale' => 1, 'kept-extra-live' => 1] || ($results['mapping'] ?? null) === ['kept-extra-live' => 1, 'removed-stale' => 1]);
    check('use the newest', $results['outcome'] === ['untouched' => 1]);

    scenario('A stale mapping, and an account that is mapped to someone else');
    google('live', 'someone');
    $Other = person('other', ['live'], 'someone@example.org');
    $User = person('someone', ['stale']);
    [$results, $Job] = push();
    check('is kept, and so is the other one', !World::$writes && mappings($User) === [2 => ['stale', 'manual']] && mappings($Other) === [1 => ['live', 'manual']]);
    check('gives a warning', $Job->has('warning', 'someone', 'live') && ($results['mapping'] ?? null) === ['kept-stale-conflict' => 1]);

    foreach (['exception', 'error', 'empty'] as $failure) {
        scenario("Stale mappings, and an account that cannot be created: $failure");
        World::$createFails = $failure;
        $User = person('someone', ['stale-1', 'stale-2']);
        push();
        check('are left alone', !World::$writes && count(mappings($User)) === 2);
    }

    scenario('Stale mappings of someone without an email address at the domain');
    google('live', 'matched');
    person('matched', ['stale-1'], null);
    person('unmatched', ['stale-2'], null);
    push();
    check('are left alone', !World::$writes && !World::$created);

    scenario('Pretending');
    google('live', 'matched');
    google('live-2', 'linked');
    person('matched', ['stale-1', 'stale-2']);
    person('unmatched', ['stale-3', 'stale-4']);
    person('linked', ['stale-5', 'live-2']);
    person('new');
    $before = World::$mappings;
    [$results, $Job] = push(true);
    check('writes nothing', !World::$writes && !World::$created && World::$mappings === $before);
    check('logs and counts what it would do', $Job->has('notice', 'Replacing', 'matched', 'stale-2', 'live') && $Job->has('notice', 'Replacing', 'unmatched', 'stale-4')
        && ($results['mapping'] ?? null) == ['replaced-from-match' => 1, 'replaced-from-create' => 1, 'removed-stale' => 3]);

    scenario('No accounts returned by Google');
    World::$googleUsers = [];
    person('someone', ['stale-1', 'stale-2']);
    person('new');
    [$results, $Job] = push();
    check('changes nothing', !World::$writes && !World::$created);
    check('is logged as an error', $Job->has('error', 'no users'));

    scenario('No mapping');
    google('live', 'matched');
    $Matched = person('matched');
    $Unmatched = person('unmatched');
    [$results, $Job] = push();
    check('is saved for an account that is found', mappings($Matched) === [1 => ['live', 'matching']]);
    check('is saved for an account that is created', mappings($Unmatched) === [2 => ['created-1', 'creation']]);
    check('is counted as before', ($results['mapping'] ?? null) === ['saved-from-match' => 1, 'saved-from-create' => 1]);

    foreach (['Disabled', 'Contact'] as $accountLevel) {
        scenario("People at the account level $accountLevel");
        google('live-1', 'matched');
        google('live-2', 'mailbox');
        google('live-3', 'linked');
        $people = [
            person('matched'),
            person('other-name', [], 'mailbox@example.org'),
            person('linked', ['live-3']),
            person('stale', ['stale-1', 'stale-2']),
            person('new')
        ];
        foreach ($people as $User) {
            $User->AccountLevel = $accountLevel;
            $User->LastName = 'Changed';
        }
        $before = World::$mappings;
        [$results, $Job] = push();
        check('get no account', !World::$created);
        check('keep their account as it is', !World::$patched);
        check('keep their mappings as they are', !World::$writes && World::$mappings === $before);
        check('are not counted', !isset($results['analyzed']['local']) && !isset($results['outcome']));
        [$results, $Job] = push(true);
        check('are left out when pretending too', !isset($Job->log['warning']) && count($Job->log['notice']) === 1 && !isset($results['outcome']));
    }

    foreach (['User', 'Staff', 'Administrator', 'Developer'] as $accountLevel) {
        scenario("People at the account level $accountLevel");
        google('live', 'linked');
        $Linked = person('linked', ['live']);
        $New = person('new');
        $Linked->AccountLevel = $New->AccountLevel = $accountLevel;
        $Linked->LastName = 'Changed';
        push();
        check('are pushed', World::$created === 1 && World::$patched === ['live'] && mappings($New) === [2 => ['created-1', 'creation']]);
    }

    echo $failures ? "\n$failures FAILED\n" : "\nAll passed\n";
    exit($failures ? 1 : 0);
}
