<?php

/**
 * Runs the password push and the lock handlers against a fake Google and a
 * fake database: php tests/password-push.php
 *
 * The connector, its event handlers and its config file are the real ones.
 * Fakes stand in for the framework, and for curl, so nothing leaves the
 * machine. Set SLATE_USER_CLASS to the path of Slate's own User class to use
 * that instead of the copy of its password methods below.
 */

namespace {
    error_reporting(E_ALL);
    ini_set('zend.exception_ignore_args', '0');
    set_error_handler(function ($level, $message, $file, $line) {
        throw new \ErrorException($message, 0, $level, $file, $line);
    });

    class World
    {
        public static $rows = [];      // ID => saved password hash
        public static $locked = [];    // IDs
        public static $mappings = [];  // ID => Google id, or several from oldest to newest
        public static $mutexes = [];
        public static $mutexAvailable = true;
        public static $requests = [];  // what reached Google
        public static $respond;        // fn($request) => [status, body] or false for no answer
        public static $log = '';
        public static $shutdown = [];
        public static $onLock;         // runs when a mutex is acquired

        public static function reset()
        {
            self::$rows = self::$locked = self::$mappings = self::$mutexes = self::$requests = self::$shutdown = [];
            self::$mutexAvailable = true;
            self::$respond = self::$onLock = null;
            Cache::$values = [];
            Slate\Connectors\GSuite\Connector::$pushPasswords = true;
            Slate\Connectors\GSuite\Connector::$pushPasswordsByEmail = false;
        }

        // the end of a request
        public static function endRequest()
        {
            foreach (self::$shutdown as $callback) {
                $callback();
            }
            self::$shutdown = [];
        }

        public static function sent($method, $pathEnd = '')
        {
            return array_values(array_filter(self::$requests, function ($request) use ($method, $pathEnd) {
                return $request['method'] === $method && ($pathEnd === '' || substr($request['url'], -strlen($pathEnd)) === $pathEnd);
            }));
        }

        public static function passwordsSent()
        {
            return array_map(function ($request) {
                return json_decode($request['body'], true)['password'];
            }, self::sent('PATCH'));
        }
    }

    class Cache
    {
        public static $values = [];
        public static function fetch($key) { return self::$values[$key] ?? false; }
        public static function store($key, $value, $ttl = 0) { self::$values[$key] = $value; }
    }

    class DB
    {
        public static function oneValue($query, $params = [])
        {
            if (strpos($query, 'GET_LOCK')) {
                if (!World::$mutexAvailable) {
                    return '0';
                }
                World::$mutexes[] = $query;
                if (World::$onLock) {
                    (World::$onLock)();
                }
                return '1';
            }
            if (strpos($query, 'RELEASE_LOCK')) {
                array_pop(World::$mutexes);
                return '1';
            }
            if (strpos($query, 'SELECT Password') === 0 || strpos($query, 'SELECT `%s`') === 0) {
                return World::$rows[end($params)] ?? false;
            }
            throw new \Exception("Unexpected query: $query");
        }
    }
}

namespace Psr\Http\Message {
    interface MessageInterface {}
    interface UriInterface {}
}

namespace Psr\Log {
    interface LoggerInterface {}
}

namespace Firebase\JWT {
    class JWT
    {
        public static function encode($payload, $key, $algorithm) { return 'signed'; }
    }
}

namespace Emergence\Http\Message {
    class Uri implements \Psr\Http\Message\UriInterface
    {
        private $url;
        public function __construct($url) { $this->url = $url; }
        public function __toString() { return $this->url; }
    }

    class Request implements \Psr\Http\Message\MessageInterface
    {
        private $parts;
        public function __construct($method, $url, $headers, $body) { $this->parts = [$method, $url, $headers, $body]; }
        public function withAddedHeader($name, $value) { $new = clone $this; $new->parts[2][$name] = $value; return $new; }
        public function getMethod() { return $this->parts[0]; }
        public function getUri() { return $this->parts[1]; }
        public function getHeaders() { return $this->parts[2]; }
        public function getBody() { return $this->parts[3]; }
    }
}

namespace Emergence {
    // writes what the framework's logger does, with the arguments of callers,
    // and more: it prints arrays and objects among them in full
    class Logger implements \Psr\Log\LoggerInterface
    {
        public static function getLogger() { return new static(); }

        public function __call($level, $arguments)
        {
            $frames = array_map(function ($frame) {
                return [$frame['function'], $frame['args'] ?? []];
            }, debug_backtrace(DEBUG_BACKTRACE_PROVIDE_OBJECT));

            \World::$log .= "[$level] " . print_r($arguments, true) . print_r($frames, true);
        }

        public static function __callStatic($name, $arguments) { (new static())->__call($name, $arguments); }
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
        public $ExternalIdentifier;

        public static function getAllByWhere($conditions, $options = [])
        {
            $Mappings = array_map(function ($googleId) {
                $Mapping = new self();
                $Mapping->ExternalIdentifier = $googleId;
                return $Mapping;
            }, (array)(\World::$mappings[$conditions['ContextID']] ?? []));

            return ($options['order'] ?? null) === ['ID' => 'DESC'] ? array_reverse($Mappings) : $Mappings;
        }

        public static function getByWhere($conditions, $options = [])
        {
            return static::getAllByWhere($conditions, $options)[0] ?? null;
        }
    }
}

namespace Emergence\People\ContactPoint {
    class Email
    {
        public $address;
        public function __construct($address) { $this->address = $address; }
        public function getDomainName() { return substr(strstr($this->address, '@'), 1); }
    }
}

namespace Emergence\People {
    interface IPerson {}
    interface IUser {}

    // the parts of an active record that matter here
    class Person implements IPerson
    {
        public static $tableName = 'people';
        public static $subClasses = [];
        public static $saveFails = false;
        protected $record = ['ID' => null, 'Password' => null, 'TemporaryPassword' => null, 'Username' => 'someone', 'AccountLevel' => 'User'];
        protected $original = [];
        public $PrimaryEmail;
        public $ContactPoints = [];

        public static function __classLoaded() {}
        protected static function _cn($field) { return $field; }
        public static function getRootClass() { return self::class; }
        public function isFieldDirty($field) { return !$this->record['ID'] || array_key_exists($field, $this->original); }

        public function getValue($name)
        {
            switch ($name) {
                case 'isPhantom': return !$this->record['ID'];
                case 'isDirty': return !$this->record['ID'] || $this->original;
                case 'originalValues': return $this->original;
                default: return $this->record[$name];
            }
        }

        public function __get($name) { return $this->getValue($name); }

        public function __set($name, $value)
        {
            if ($this->record['ID']) {
                $this->original[$name] = $this->record[$name];
            }
            $this->record[$name] = $value;
        }

        public function save($deep = true)
        {
            if (self::$saveFails) {
                throw new \Exception('Cannot save invalid record');
            }
            $this->record['ID'] = $this->record['ID'] ?: count(\World::$rows) + 1;
            \World::$rows[$this->record['ID']] = $this->record['Password'];
        }
    }

    if ($userClass = getenv('SLATE_USER_CLASS')) {
        require $userClass;

        // these are next to it in Slate versions that have them
        foreach (['UnacceptablePasswordException', 'PasswordRequirements'] as $class) {
            $file = dirname($userClass, 3) . "/Slate/People/$class.php";
            if (is_file($file)) {
                require $file;
            }
        }
    } else {
        class User extends Person
        {
            public static $onPasswordSet;

            public function verifyPassword($password)
            {
                $stored = \DB::oneValue('SELECT Password', [$this->ID]);
                if ($stored[0] == '$') {
                    return password_verify($password, $stored);
                }
                if (sha1($password) == $stored) {
                    $this->storeClearPassword($password);
                    $this->save();
                    return true;
                }
                return false;
            }

            public function setClearPassword(#[\SensitiveParameter] $password) { $this->storeClearPassword($password); }

            protected function storeClearPassword(#[\SensitiveParameter] $password)
            {
                $this->Password = password_hash($password, PASSWORD_DEFAULT);
                $this->TemporaryPassword = null;
                if (is_callable(static::$onPasswordSet)) {
                    call_user_func(static::$onPasswordSet, $password, $this);
                }
            }

            public function setTemporaryPassword($password = null)
            {
                $this->setClearPassword($password);
                $this->TemporaryPassword = $password;
            }
        }
    }
}

namespace Slate\People\AccountLock {
    class PreviousPasswordException extends \Exception {}

    class AccountLocker
    {
        public static function isLocked(int $id): bool { return in_array($id, \World::$locked); }
        public static function isPreviousPassword($User, $password) { return false; }
    }
}

// PHP looks for functions in the caller's namespace first
namespace Slate\Connectors\GSuite {
    function curl_init($url) { return (object)['url' => $url, 'options' => []]; }
    function curl_setopt($ch, $option, $value) { $ch->options[$option] = $value; }
    function curl_close($ch) {}
    function curl_error($ch) { return 'Operation timed out'; }
    function curl_getinfo($ch) { return $ch->status; }

    function curl_exec($ch)
    {
        $request = [
            'method' => $ch->options[CURLOPT_CUSTOMREQUEST] ?? (isset($ch->options[CURLOPT_POST]) ? 'POST' : 'GET'),
            'url' => $ch->url,
            'body' => $ch->options[CURLOPT_POSTFIELDS] ?? '',
            'timeout' => $ch->options[CURLOPT_TIMEOUT] ?? null,
            'mutexes' => count(\World::$mutexes)
        ];
        \World::$requests[] = $request;

        $response = \World::$respond ? (\World::$respond)($request) : null;
        if ($response === null) {
            $response = strpos($ch->url, '/token') ? [200, '{"access_token":"t","expires_in":3600}'] : [200, '{}'];
        }
        $ch->status = $response ? $response[0] : 0;
        return $response ? $response[1] : false;
    }

    function register_shutdown_function($callback) { \World::$shutdown[] = $callback; }
}

namespace {
    use Emergence\People\ContactPoint\Email;
    use Emergence\People\Person;
    use Emergence\People\User;
    use Slate\Connectors\GSuite\API;
    use Slate\Connectors\GSuite\Connector;

    $root = dirname(__DIR__);
    require "$root/php-classes/Slate/Connectors/GSuite/API.php";
    require "$root/php-classes/Slate/Connectors/GSuite/Connector.php";

    $offByDefault = !Connector::$pushPasswords && !Connector::$pushPasswordsByEmail;

    API::$clientEmail = 'service@project.example.com';
    API::$privateKey = 'key';
    API::$domain = 'example.org';
    API::$adminUser = 'admin@example.org';

    // a callable that a site already had
    $chained = 0;
    User::$onPasswordSet = function () use (&$chained) { $chained++; };
    require "$root/php-config/Emergence/People/User.config.d/gsuite-password.php";

    // the same for the requirements, which an older Slate never loads
    $hasRequirements = class_exists(Slate\People\PasswordRequirements::class, false);
    if (!$hasRequirements) {
        eval('namespace Slate\People; class PasswordRequirements { public static $sources = []; }');
    }
    require "$root/php-config/Slate/People/PasswordRequirements.config.d/gsuite.php";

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
        Person::$saveFails = false;
    }

    function person($googleId = 'google-1', $oldHash = null)
    {
        $User = new User();
        $User->Password = $oldHash ?: password_hash('old password', PASSWORD_DEFAULT);
        $User->save();
        if ($googleId) {
            World::$mappings[$User->ID] = $googleId;
        }
        return $User;
    }

    // what Slate does with the handlers when an account is locked
    function lock($User)
    {
        World::$locked[] = $User->ID;
        $_EVENT = ['Person' => $User];
        $files = glob(dirname(__DIR__) . '/event-handlers/Slate/People/accountLocked/*.php');
        sort($files);
        $results = [];
        foreach ($files as $file) {
            if ($result = include $file) {
                $results[$result['connector']] = $result;
            }
        }
        return $results;
    }

    const SECRET = 'S3cret-clear-pw';
    $clear = [SECRET];


    scenario('A saved change');
    $User = person();
    $User->setClearPassword(SECRET);
    check('is not sent before the end of the request', !World::$requests);
    $User->save();
    World::endRequest();
    World::endRequest();
    check('is sent once', World::passwordsSent() === [SECRET]);
    $patch = World::sent('PATCH')[0];
    check('goes to the mapped account', $patch['url'] === 'https://www.googleapis.com/admin/directory/v1/users/google-1');
    check('has a timeout', $patch['timeout'] === API::$passwordTimeout);
    check('is sent under the mutex, which is released', $patch['mutexes'] === 1 && !World::$mutexes);
    check('still calls the callable that was there', $chained === 1);

    scenario('Several changes in one request');
    $User = person();
    $User->setTemporaryPassword('temporary-1');
    $User->setClearPassword(SECRET);
    $User->save();
    $Other = person('google-2');
    $Other->setClearPassword('another-secret');
    $Other->save();
    World::endRequest();
    check('send the last password of each person', World::passwordsSent() === [SECRET, 'another-secret']);
    $clear[] = 'temporary-1';
    $clear[] = 'another-secret';

    scenario('A save that fails');
    $User = person();
    $User->setClearPassword(SECRET);
    Person::$saveFails = true;
    try {
        $User->save();
    } catch (Exception $e) {
    }
    World::endRequest();
    check('sends nothing', !World::$requests);

    scenario('A new user who is never saved');
    $User = new User();
    $User->setClearPassword(SECRET);
    World::endRequest();
    check('sends nothing', !World::$requests);

    scenario('A password changed again by another request');
    $User = person();
    $User->setClearPassword(SECRET);
    $User->save();
    World::$onLock = function () use ($User) { World::$rows[$User->ID] = password_hash('newer', PASSWORD_DEFAULT); };
    World::endRequest();
    check('is left to that request', !World::sent('PATCH'));

    scenario('The setting');
    check('is off by default', $offByDefault);
    Connector::$pushPasswords = false;
    $User = person();
    $User->setClearPassword(SECRET);
    $User->save();
    World::endRequest();
    check('when off, a change sends nothing', !World::$requests);
    $results = lock($User);
    check('when off, a lock only signs out', !World::sent('PATCH') && count(World::sent('POST', '/signOut')) === 1 && array_keys($results) === ['Google']);

    scenario('A login that only renews an old hash');
    $User = person('google-1', sha1(SECRET));
    check('is accepted and stores a new hash', $User->verifyPassword(SECRET) && World::$rows[$User->ID][0] === '$');
    World::endRequest();
    check('sends nothing', !World::$requests);

    scenario('An account that is not mapped');
    $User = person(null);
    $User->PrimaryEmail = new Email('some.one@example.org');
    $User->setClearPassword(SECRET);
    $User->save();
    World::endRequest();
    check('is left alone, though its email address matches', !World::$requests);
    $results = lock($User);
    check('is reported as such by a lock', !World::sent('PATCH') && !$results['Google password']['success']);
    World::$locked = [];
    Connector::$pushPasswordsByEmail = true;
    $User->setClearPassword(SECRET);
    $User->save();
    World::endRequest();
    check('is found by address if the site allows it', strrchr(World::sent('PATCH')[0]['url'], '/') === '/some.one%40example.org');

    scenario('A person with several mappings');
    $User = person(['google-old', 'google-new']);
    $User->setClearPassword(SECRET);
    $User->save();
    World::endRequest();
    check('has the password sent to the newest only', array_column(World::sent('PATCH'), 'url') === ['https://www.googleapis.com/admin/directory/v1/users/google-new']);
    World::$requests = [];
    lock($User);
    check('has the newest only locked', count(World::sent('PATCH')) === 1 && count(World::sent('PATCH', '/google-new')) === 1);
    check('has the newest only signed out', count(World::sent('POST', '/signOut')) === 1 && count(World::sent('POST', '/google-new/signOut')) === 1);

    foreach ([
        'no answer' => false,
        'a refusal' => [403, '{"error":{"message":"Not Authorized to access this resource/api"}}'],
        'a weak password' => [400, '{"error":{"message":"Invalid Password"}}'],
        'no such account' => [404, '{"error":{"message":"Resource Not Found: userKey"}}'],
        'an answer that repeats the password' => [400, '{"error":{"message":"Bad value ' . SECRET . '"}}'],
        'a server error that is not JSON' => [503, '<html>']
    ] as $name => $response) {
        scenario("Google failure: $name");
        $User = person();
        World::$respond = function ($request) use ($response) { return $request['method'] === 'PATCH' ? $response : null; };
        $User->setClearPassword(SECRET);
        $User->save();
        $before = strlen(World::$log);
        World::endRequest();
        check('leaves the Slate password changed', password_verify(SECRET, World::$rows[$User->ID]));
        check('is logged with the person and not thrown', strpos(substr(World::$log, $before), '[personId] => ' . $User->ID) !== false);
        check('releases the mutex', !World::$mutexes);
    }

    scenario('Google refuses the access token');
    World::$respond = function () { return [401, '{"error":"unauthorized_client","error_description":"Client is unauthorized"}']; };
    $User = person();
    $User->setClearPassword(SECRET);
    $User->save();
    World::endRequest();
    check('leaves the Slate password changed', password_verify(SECRET, World::$rows[$User->ID]) && !World::sent('PATCH'));

    scenario('A large import while Google is down');
    World::$respond = function () { return false; };
    for ($i = 0; $i < 10; $i++) {
        $User = person("google-$i");
        $User->setClearPassword(SECRET);
        $User->save();
    }
    World::endRequest();
    check('gives up after three', count(World::$requests) === 3);

    scenario("Passwords outside Google's limits, from a Slate that does not refuse them");
    $sources = Slate\People\PasswordRequirements::$sources;
    Slate\People\PasswordRequirements::$sources = [];
    foreach (['7 chars', str_repeat('x', 101), 'pässword-long', "line\nbreak-long"] as $password) {
        $User = person();
        $User->setClearPassword($password);
        $User->save();
        $clear[] = $password;
    }
    World::endRequest();
    check('are not sent', !World::sent('PATCH'));
    Slate\People\PasswordRequirements::$sources = $sources;

    scenario('A lock');
    $User = person();
    $results = lock($User);
    $first = World::passwordsSent()[0];
    check('sets a password of 64 random characters', preg_match('/^[0-9a-f]{64}$/', $first) === 1);
    check('then signs out', substr(end(World::$requests)['url'], -8) === '/signOut' && count(World::sent('POST', '/signOut')) === 1);
    check('reports both', $results['Google password']['success'] && $results['Google']['success']);
    lock($User);
    check('sets another one when repeated', World::passwordsSent()[1] !== $first);
    check('does not show it', strpos(print_r($results, true), $first) === false);
    $clear[] = $first;

    scenario('A password set while locked');
    $User = person();
    World::$locked = [$User->ID];
    $User->setTemporaryPassword(SECRET);
    $User->save();
    World::endRequest();
    check('is not sent', !World::sent('PATCH'));

    scenario('A lock that comes in before the password was sent');
    $User = person();
    $User->setClearPassword(SECRET);
    $User->save();
    World::$onLock = function () use ($User) { World::$locked = [$User->ID]; };
    World::endRequest();
    check('keeps it from being sent', !World::sent('PATCH'));

    scenario('An unlock with a code, which saves the password before it lifts the lock');
    $User = person();
    World::$locked = [$User->ID];
    $User->setClearPassword(SECRET);
    $User->save();
    World::$locked = [];
    World::endRequest();
    check('sends the new password', World::passwordsSent() === [SECRET]);

    scenario('A lock when Google refuses the password');
    World::$respond = function ($request) { return $request['method'] === 'PATCH' ? [403, '{"error":{"message":"Not Authorized"}}'] : null; };
    $results = lock(person());
    check('reports that and still signs out', !$results['Google password']['success'] && $results['Google']['success'] && World::sent('POST', '/signOut'));

    scenario('A lock when Google refuses the sign-out');
    World::$respond = function ($request) { return strpos($request['url'], '/signOut') ? [403, '{"error":{"message":"Not Authorized"}}'] : null; };
    $results = lock(person());
    check('reports that and still sets a password', $results['Google password']['success'] && !$results['Google']['success'] && World::sent('PATCH'));

    scenario('A lock while the mutex is taken');
    World::$mutexAvailable = false;
    $results = lock(person());
    check('goes ahead', $results['Google password']['success'] && World::sent('PATCH'));

    scenario('The password requirements');
    $source = Slate\People\PasswordRequirements::$sources['gsuite'];
    Connector::$pushPasswords = false;
    check('are none while the push is off', $source() === null);
    Connector::$pushPasswords = true;
    check("are Google's once it is on, also when that is set later", $source() === [
        'minLength' => 8, 'maxLength' => 100, 'asciiOnly' => true, 'noOuterSpaces' => true
    ]);

    if ($hasRequirements) {
        $User = person('google-1', sha1('old'));
        $refused = [];
        foreach (['seven77', str_repeat('x', 101), 'pass-wörd-1', ' space-first', 'space-last '] as $password) {
            try {
                $User->setClearPassword($password);
            } catch (Slate\People\UnacceptablePasswordException $e) {
                $refused[] = $password;
            }
        }
        World::endRequest();
        check('refuse what Google would, in Slate', count($refused) === 5);
        check('leave the password as it was, and send nothing', $User->Password === sha1('old') && !World::$requests);
        check('do not stop an old short password from logging in, or its hash from being upgraded',
            $User->verifyPassword('old') && $User->Password[0] === '$');

        $User->setTemporaryPassword();
        $User->save();
        World::endRequest();
        check('are met by a generated password, which is sent', World::passwordsSent() === [$User->TemporaryPassword]);

        Connector::$pushPasswords = false;
        $User->setClearPassword('short');
        check('are gone when the push is off', $User->verifyPassword('short'));
    } else {
        echo "  --    not run against Slate's own check: SLATE_USER_CLASS is not set to a version that has it\n";
    }

    scenario('The clear password');
    World::$respond = function ($request) { return $request['method'] === 'PATCH' ? false : null; };
    $trace = '';
    try {
        API::setUserPassword('google-1', SECRET);
    } catch (Exception $e) {
        $trace = print_r($e, true) . $e;
    }
    check('is not in an exception or its trace', strpos($trace, 'setUserPassword') !== false && strpos($trace, SECRET) === false);
    $found = array_filter($clear, function ($password) { return strpos(World::$log, $password) !== false; });
    check('is not in the log, nor in the arguments logged with it', strlen(World::$log) > 1000 && !$found);
    check('is not kept in memory', !(new ReflectionProperty(Connector::class, 'pendingPasswords'))->getValue());

    echo $failures ? "\n$failures FAILED\n" : "\nAll passed\n";
    exit($failures ? 1 : 0);
}
