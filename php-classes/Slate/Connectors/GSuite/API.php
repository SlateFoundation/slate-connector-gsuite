<?php

namespace Slate\Connectors\GSuite;

use Cache;
use Emergence\Logger;
use Emergence\Http\Message\Request;
use Emergence\Http\Message\Uri;
use Emergence\People\IPerson;
use Emergence\People\ContactPoint\Email;
use Firebase\JWT\JWT;
use Psr\Http\Message\MessageInterface;
use Psr\Http\Message\UriInterface;
use Psr\Log\LoggerInterface;

class API
{
    const USER_SCOPE = 'https://www.googleapis.com/auth/admin.directory.user';
    const USER_SECURITY_SCOPE = 'https://www.googleapis.com/auth/admin.directory.user.security';

    public static $clientId;
    public static $clientEmail;
    public static $privateKey;

    public static $domain;
    public static $adminUser;

    public static $skew = 60;
    public static $expiry = 3600;

    // seconds
    public static $connectTimeout = 10;
    public static $authTimeout = 15;
    public static $signOutTimeout = 15;
    public static $passwordTimeout = 10;

    public static $defaultLogger = Logger::class;

    /*
    * Returns \Emergence\Http\Message\Uri Object
    */

    public static function buildUrl($url)
    {
        $apiHost = 'https://www.googleapis.com/';

        if ($url instanceof UriInterface) {
            if ($url->getScheme() && $url->getHost()) {
                return $url;
            }
        } else {
            if (strpos($url, 'https://') === 0 || strpos($url, 'http://') === 0) {
                return $url;
            }
        }

        return new Uri($apiHost . ltrim((string)$url, '/'));
    }

    public static function formatHeaders(array $headers = [])
    {
        $formattedHeaders = [];

        foreach ($headers as $name => $values) {
            if (is_array($values)) {
                $formattedHeaders[] = sprintf('%s: %s', $name, join(', ', $values));
            } else {
                $formattedHeaders[] = sprintf('%s: %s', $name, (string)$values);
            }
        }

        return $formattedHeaders;
    }

    public static function buildRequest(
        $method,
        $path,
        #[\SensitiveParameter]
        ?array $params = null,
        array $headers = [],
        array $options = []
    ) {
        // build method
        $method = strtolower($method);
        // build url
        $url = static::buildUrl($path);

        if ('get' == $method && !empty($params)) {
            $query = preg_replace('/(%5B)\d+(%5D=)/i', '$1$2', http_build_query($params));
            $currentQuery = $url->getQuery();
            $url = $url->withQuery(join('&', array_filter([$query, $currentQuery])));
        }

        // build body
        $body = null;

        if ('get' != $method && !empty($params)) {
            if (!empty($options['form_encode'])) {
                $headers['Content-Type'] = 'application/x-www-form-urlencoded';
                $body = http_build_query($params);
            } else {
                $headers['Content-Type'] = 'application/json';
                $body = json_encode($params);
            }
        }

        // return PSR-7 request
        return new Request($method, $url, $headers, $body);
    }

    public static function buildAndExecuteRequest(
        $method,
        $path,
        #[\SensitiveParameter]
        ?array $params = null,
        array $headers = [],
        array $options = []
    ) {
        $request = static::buildRequest($method, $path, $params, $headers, $options);

        return static::execute($request, $options);
    }

    public static function execute(
        #[\SensitiveParameter]
        MessageInterface $Request,
        array $options = [],
        ?LoggerInterface $Logger = null
    ) {
        if (!$Logger) {
            $Logger = new static::$defaultLogger();
        }

        $Request = $Request->withAddedHeader('User-Agent', 'emergence');
        // configure curl
        $ch = curl_init((string)$Request->getUri());

        // configure timeouts
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, static::$connectTimeout);

        if (!empty($options['timeout'])) {
            curl_setopt($ch, CURLOPT_TIMEOUT, $options['timeout']);
        }

        // configure output
        if (!empty($options['outputPath'])) {
            $fp = fopen($options['outputPath'], 'w');
            curl_setopt($ch, CURLOPT_FILE, $fp);
        } else {
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        }

        // configure method and body
        $method = strtolower($Request->getMethod());
        if ($method != 'get') {
            curl_setopt($ch, CURLOPT_POST, true);

            if ($method != 'post') {
                // method names are case-sensitive
                curl_setopt($ch, CURLOPT_CUSTOMREQUEST, strtoupper($method));
            }

            // set an empty body too, so that curl sends Content-Length: 0
            curl_setopt($ch, CURLOPT_POSTFIELDS, (string)$Request->getBody());
        }

        // configure headers
        curl_setopt($ch, CURLOPT_HTTPHEADER, static::formatHeaders($Request->getHeaders()));

        // execute request
        $response = curl_exec($ch);
        $responseCode = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $curlError = curl_error($ch);
        curl_close($ch);

        // close output stream or parse response JSON
        $responseData = null;

        if (isset($fp)) {
            fclose($fp);
        } elseif (is_string($response) && $response !== '') {
            $responseData = json_decode($response, true);
        }

        // check for errors
        if ($response === false) {
            throw new \RuntimeException("Google API request failed: {$curlError}");
        }

        if ($responseCode >= 400 || $responseCode < 200) {
            $errorMessage = null;

            // the token endpoint gives error as a string, others as an object
            $error = is_array($responseData) ? ($responseData['error'] ?? null) : null;

            if (is_array($error)) {
                $errorMessage = $error['message'] ?? null;
            } elseif (is_string($error)) {
                $errorMessage = $responseData['error_description'] ?? $error;
            }

            throw new \RuntimeException(
                (
                    $errorMessage
                    ? "Google API request failed with error: {$errorMessage}"
                    : "Google API request failed with code: {$responseCode}"
                ),
                $responseCode
            );
        }

        return $responseData;
    }

    public static function getDomainEmail(?IPerson $User = null)
    {
        if (!$User) {
            $User = $GLOBALS['Session']->Person;
        }

        if (is_a($User->PrimaryEmail, Email::class) && $User->PrimaryEmail->getDomainName() == static::$domain) {
            return $User->PrimaryEmail;
        }

        $DomainEmailPoint = null;
        foreach ($User->ContactPoints AS $ContactPoint) {
            if (is_a($ContactPoint, Email::class) && $ContactPoint->getDomainName() == static::$domain) {
                $DomainEmailPoint = $ContactPoint;
                break;
            }
        }

        return $DomainEmailPoint;
    }

    protected static function getAuthorizationHeaders($scope, $user = null)
    {
        $accessToken = static::getAccessToken(
            $scope,
            $user
        );

        return [
            'Authorization' => 'Bearer '. $accessToken
        ];
    }

    public static function getAccessToken($scope, $user = null, $ignoreCache = false)
    {
        if (!$user) {
            $user = static::$adminUser;
        }

        $cacheKey = sprintf('gsuite_accesstoken:%s/%s', $scope, $user);

        if ($ignoreCache === true || !$token = Cache::fetch($cacheKey)) {

            $assertion = [
                'iss' => static::$clientEmail,
                'sub' => $user,
                'aud' => (string)static::buildUrl('/oauth2/v4/token'),
                'exp' => time() + static::$expiry,
                'iat' => time() - static::$skew,
                'scope' => $scope
            ];

            $params = [
                'assertion' => JWT::encode($assertion, static::$privateKey, 'RS256'),
                'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer'
            ];

            $response = static::buildAndExecuteRequest('POST', '/oauth2/v4/token', $params, [], [
                'timeout' => static::$authTimeout
            ]);
            $token = $response['access_token'] ?? null;

            if (!$token) {
                throw new \Exception($response['error'] ?? 'Unable to get Access Token. Please contact an Administrator.');
            }

            Cache::store(
                $cacheKey,
                $token,
                ($response['expires_in'] ?? static::$expiry) - static::$skew
            );
        }

        return $token;
    }

    public static function getAllResults($resultsKey, $path, array $params = [], array $headers = [], array $options = [])
    {
        if (!isset($params['maxResults'])) {
            $params['maxResults'] = 500;
        }

        if (isset($params['fields'])) {
            $params['fields'] .= ',nextPageToken';
        } else {
            $params['fields'] = 'nextPageToken';
        }

        $page = static::buildAndExecuteRequest('GET', $path, $params, $headers, $options);
        // a page with no results omits the key, and an empty body decodes to null
        $results = $page[$resultsKey] ?? [];

        while (!empty($page['nextPageToken'])) {
            $page = static::buildAndExecuteRequest('GET', $path, array_merge($params, [
                'pageToken' => $page['nextPageToken']
            ]), $headers, $options);

            $results = array_merge($results, $page[$resultsKey] ?? []);
        }

        return $results;
    }

    public static function getAllUsers($params = [])
    {
        $headers = static::getAuthorizationHeaders('https://www.googleapis.com/auth/admin.directory.user');

        $params['domain'] = static::$domain;
        $path = new Uri('https://www.googleapis.com/admin/directory/v1/users');

        return static::getAllResults(
            'users',
            $path,
            $params,
            $headers
        );
    }

    // Patch user: https://developers.google.com/admin-sdk/directory/v1/reference/users/patch
    public static function patchUser($userKey, $data)
    {
        $headers = static::getAuthorizationHeaders('https://www.googleapis.com/auth/admin.directory.user');
        return static::buildAndExecuteRequest('PATCH', "/admin/directory/v1/users/$userKey", $data, $headers);
    }

    /**
     * Set a user's password. Never creates a user: Google answers 404 for an
     * unknown one.
     *
     * Sent as clear text over TLS and not as a hash, because Google cannot
     * apply its length and strength rules to a hash.
     *
     * The attributes in this class keep the password out of stack traces. They
     * are on lines of their own so that PHP 7 reads them as comments.
     *
     * @see https://developers.google.com/workspace/admin/directory/v1/guides/manage-users
     */
    public static function setUserPassword(
        $userKey,
        #[\SensitiveParameter]
        $password,
        $timeout = null
    ) {
        $headers = static::getAuthorizationHeaders(static::USER_SCOPE);

        try {
            static::buildAndExecuteRequest(
                'PATCH',
                '/admin/directory/v1/users/' . rawurlencode((string)$userKey),
                ['password' => (string)$password],
                $headers,
                ['timeout' => $timeout ?: static::$passwordTimeout]
            );
        } catch (\Exception $e) {
            // in case the answer repeats what was sent; the original is not
            // chained, because its message would come along
            throw new \RuntimeException(
                str_replace((string)$password, '[password]', $e->getMessage()),
                $e->getCode()
            );
        }
    }

    // Create user: https://developers.google.com/admin-sdk/directory/v1/reference/users/insert
    public static function createUser($data)
    {
        $headers = static::getAuthorizationHeaders('https://www.googleapis.com/auth/admin.directory.user');
        return static::buildAndExecuteRequest('POST', "/admin/directory/v1/users", $data, $headers);
    }

    // Sign out user everywhere: https://developers.google.com/admin-sdk/directory/reference/rest/v1/users/signOut
    public static function signOutUser($userKey, $timeout = null)
    {
        $headers = static::getAuthorizationHeaders(static::USER_SECURITY_SCOPE);

        // the response body is empty
        static::buildAndExecuteRequest(
            'POST',
            '/admin/directory/v1/users/' . rawurlencode((string)$userKey) . '/signOut',
            null,
            $headers,
            ['timeout' => $timeout ?: static::$signOutTimeout]
        );
    }
}
