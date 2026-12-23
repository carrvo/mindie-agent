<?php

global $issuer, $app_url, $cookie_jar;

require_once '/usr/src/mindie-idp/selfauth/index.php';

define('MINTOKEN_CURL_TIMEOUT', (int)getenv('MINTOKEN_CURL_TIMEOUT'));

$issuer = 'http' . (isset($_SERVER['HTTPS']) ? 's' : '') . '://' . $_SERVER['HTTP_HOST'];
$app_url = $issuer . getenv('MIndieAgentPath');

/**
 * Credit to https://stackoverflow.com/a/30010928
 *
 * Creates a random unique temporary file, with specified parameters,
 * that does not already exist (like tempnam(), but for dirs).
 *
 * Created file will begin with the specified prefix, followed by random
 * numbers.
 *
 * @link https://php.net/manual/en/function.tempnam.php
 * @link https://www.php.net/manual/en/function.touch.php
 *
 * @param string|null $dir Base directory under which to create temp dir.
 *     If null, the default system temp dir (sys_get_temp_dir()) will be
 *     used.
 * @param string $prefix String with which to prefix created dirs.
 * @param int $mode Octal file permission mask for the newly-created dir.
 *     Should begin with a 0.
 * @param int $maxAttempts Maximum attempts before giving up (to prevent
 *     endless loops).
 * @return string|bool Full path to newly-created dir, or false on failure.
 */
function tempfile($dir = null, $prefix = 'tmp_', $maxAttempts = 1000): bool|string
{
    /* Use the system temp dir by default. */
    if (is_null($dir)) {
        $dir = sys_get_temp_dir();
    }

    /* Trim trailing slashes from $dir. */
    $dir = rtrim($dir, DIRECTORY_SEPARATOR);

    /* If we don't have permission to create a directory, fail, otherwise we will
     * be stuck in an endless loop.
     */
    if (!is_dir($dir) || !is_writable($dir)) {
        return false;
    }

    /* Make sure characters in prefix are safe. */
    if (strpbrk($prefix, '\\/:*?"<>|') !== false) {
        return false;
    }

    /* Attempt to create a random directory until it works. Abort if we reach
     * $maxAttempts. Something screwy could be happening with the filesystem
     * and our loop could otherwise become endless.
     */
    $attempts = 0;
    do {
        $path = sprintf('%s%s%s%s', $dir, DIRECTORY_SEPARATOR, $prefix, mt_rand(100000, mt_getrandmax()));
    } while (
        !touch($path) &&
        $attempts++ < $maxAttempts
    );

    return $path;
}

function getAppUrl(): string
{
    global $issuer, $app_url;
    return $app_url;
}

$cookie_jar = tempfile(null, 'mindie-agent_', 100);
if ($cookie_jar === false) {
    throw new Exception("Unable to make cookie file");
}

function initAgentCurl(string $url): CurlHandle|false
{
    global $cookie_jar;
    $curl = curl_init();
    curl_setopt($curl, CURLOPT_URL, $url);
    curl_setopt($curl, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($curl, CURLOPT_MAXREDIRS, 8);
    curl_setopt($curl, CURLOPT_TIMEOUT_MS, round(MINTOKEN_CURL_TIMEOUT * 1000));
    curl_setopt($curl, CURLOPT_CONNECTTIMEOUT_MS, 2000);
    curl_setopt($curl, CURLOPT_HTTP_VERSION, CURL_HTTP_VERSION_2);
    curl_setopt($curl, CURLOPT_COOKIEFILE, $cookie_jar); // send cookies
    curl_setopt($curl, CURLOPT_COOKIEJAR, $cookie_jar); // store received cookies

    $agent = getenv('MIndieAgentAgent');
    if ($agent === false) {
        $agent = 'MIndie-Agent (https://github.com/carrvo/mindie-agent) curl/8.5.0';
    }
    curl_setopt($curl, CURLOPT_USERAGENT, "$agent");
    
    return $curl;
}

/*
 * must call with `curl_setopt($curl, CURLOPT_HEADER, true);` first
 * Credit: https://stackoverflow.com/a/895858/7163041
 *
 * must call with `curl_setopt($curl, CURLOPT_COOKIELIST, array(''));`
 *   Credit: https://stackoverflow.com/questions/9714360/reading-cookie-when-using-curl-in-php-how-to#comment71856937_41309070
 * replace this function with `curl_getinfo($curl, CURLINFO_COOKIELIST);`
 *   (does not need `curl_setopt($curl, CURLOPT_HEADER, true);`)
 */
function parseCookies($body)
{
    preg_match_all('/^Set-Cookie:\s*([^;]*)/mi', $body, $matches);
    $cookies = array();
    foreach($matches[1] as $item) {
        parse_str($item, $cookie);
        $cookies = array_merge($cookies, $cookie);
    }
    return $cookies;
}

/*
 * Parses a raw cookie list from
 * must call with `curl_setopt($curl, CURLOPT_COOKIELIST, array(''));`
 *   Credit: https://stackoverflow.com/questions/9714360/reading-cookie-when-using-curl-in-php-how-to#comment71856937_41309070
 * `curl_getinfo($curl, CURLINFO_COOKIELIST);`
 */
function bakeCookies($raw)
{
    $baked = array();
    foreach($raw as $cookie) {
        if (preg_match('@(?<domain>[\.\w]+)\t(?<subdomains>TRUE|FALSE)\t(?<path>[/\.\w]+)\t(?<https>TRUE|FALSE)\t(?<expires>\d+)\t(?<name>[\.\w]+)\t(?<value>.*)@i', $cookie, $oven) === 1) {
            $baked = array_merge($baked, array($oven['name'] => $oven));
        }
    }
    return $baked;
}

/*
 * Credit: https://stackoverflow.com/a/35207936/7163041
 */
function build_url(array $parts) {
    return (isset($parts['scheme']) ? "{$parts['scheme']}:" : '') . 
        ((isset($parts['user']) || isset($parts['host'])) ? '//' : '') . 
        (isset($parts['user']) ? "{$parts['user']}" : '') . 
        (isset($parts['pass']) ? ":{$parts['pass']}" : '') . 
        (isset($parts['user']) ? '@' : '') . 
        (isset($parts['host']) ? "{$parts['host']}" : '') . 
        (isset($parts['port']) ? ":{$parts['port']}" : '') . 
        (isset($parts['path']) ? "{$parts['path']}" : '') . 
        (isset($parts['query']) ? "?{$parts['query']}" : '') . 
        (isset($parts['fragment']) ? "#{$parts['fragment']}" : '');
}

function login(string $login_page, string $login_field = 'url'): string {
    $curl = initAgentCurl($login_page);
    curl_setopt($curl, CURLOPT_FOLLOWLOCATION, false);
    $body = curl_exec($curl);
    curl_setopt($curl, CURLOPT_COOKIELIST, 'FLUSH'); // flush the cookies immediately, don't wait for garbage collection
    curl_close($curl);
    $error_code = curl_errno($curl);
    if ($error_code !== 0) {
        $error = curl_error($curl);
        throw new Exception("Request to `$login_page` had error `$error_code $error`");
    }

    // see https://www.php.net/manual/en/class.domdocument.php
    // see https://www.php.net/manual/en/class.dom-htmldocument.php
    $dom = new DOMDocument();
    $dom->loadHTML($body);
    $form = $dom->getElementsByTagName('form')->item(0);
    $action = $form->getAttribute('action');
    $method = filter_var($form->getAttribute('method'), FILTER_VALIDATE_REGEXP, ['options' => ['regexp' => '@^[!#$%&\'*+.^_`|~0-9a-z-]+$@i']]);
    $data = [];
    $inputs = $form->getElementsByTagName('input');
    foreach ($inputs as $input) {
        $name = $input->getAttribute('name');
        $value = $input->getAttribute('value');
        if ($name) {
            $data[$name] = $value;
        }
    }

    if (parse_url($action, PHP_URL_SCHEME) === null) {
        # need to fix because relative
        $login = parse_url($login_page);
        $login['path'] = $action;
        $action = build_url($login);
    }
    $data[$login_field] = getAppUrl();

    $curl = initAgentCurl($action);
    if (strcasecmp($method, 'GET') === 0) {
        $curl = initAgentCurl($action . '?' . http_build_query($data));
    }
    else if (strcasecmp($method, 'POST') === 0) {
        curl_setopt($curl, CURLOPT_POST, true);
        curl_setopt($curl, CURLOPT_POSTFIELDS, http_build_query($data));
    }
    else {
        throw new Exception("invalid login method $method");
    }
    curl_setopt($curl, CURLOPT_FOLLOWLOCATION, false);
    $body = curl_exec($curl);
    curl_setopt($curl, CURLOPT_COOKIELIST, 'FLUSH'); // flush the cookies immediately, don't wait for garbage collection
    $redirect = curl_getinfo($curl, CURLINFO_REDIRECT_URL);
    curl_close($curl);
    $error_code = curl_errno($curl);
    if ($error_code !== 0) {
        $error = curl_error($curl);
        throw new Exception("Request to `$action` had error `$error_code $error`");
    }

    return $redirect;
}

function followRedirectsToApp(string $redirect): string {
    // Follow redirects until reach the IDP (this app)
    $idp = parse_url($redirect);
    while (isset($idp) && strcmp($idp['host'], $_SERVER['HTTP_HOST']) !== 0 && strcmp($idp['path'], getenv('MIndieAgentPath')) !== 0) {
        $curl = initAgentCurl($redirect);
        curl_setopt($curl, CURLOPT_FOLLOWLOCATION, false);
        $body = curl_exec($curl);
        curl_setopt($curl, CURLOPT_COOKIELIST, 'FLUSH'); // flush the cookies immediately, don't wait for garbage collection
        $redirect = curl_getinfo($curl, CURLINFO_REDIRECT_URL);
        curl_close($curl);
        $error_code = curl_errno($curl);
        if ($error_code !== 0) {
            $error = curl_error($curl);
            throw new Exception("Request to `$redirect` had error `$error_code $error`");
        }
        $idp = parse_url($redirect);
    }

    return $redirect;
}

function authenticate(string $idp_request): array
{
    global $issuer, $app_url;
    $idp = parse_url($idp_request);
    if (strcmp($idp['scheme'], 'http' . (isset($_SERVER['HTTPS']) ? 's' : '')) !== 0) {
        throw new Exception('Invalid IDP: The scheme `'.$idp['scheme'].'` is invalid, expected `'.'http' . (isset($_SERVER['HTTPS']) ? 's' : '').'`.');
    }
    if (strcmp($idp['host'], $_SERVER['HTTP_HOST']) !== 0) {
        throw new Exception('Invalid IDP: The host `'.$idp['host'].'` is invalid, expected `'.$_SERVER['HTTP_HOST'].'`.');
    }
    if (strcmp($idp['path'], getenv('MIndieAgentPath')) !== 0) {
        throw new Exception('Invalid IDP: The path `'.$idp['path'].'` is invalid, expected `'.getenv('MIndieAgentPath').'`.');
    }
    parse_str($idp['query'], $idp_input);
    
    $me = filter_var($idp_input['me'], FILTER_VALIDATE_URL);
    if ($me === NULL || $me === '') {
        #throw new Exception('Invalid IDP: login did not return a me.');
        $me = getAppUrl();
    }
    $config = load_user_config($app_url, $me)[0];
    $client_id = filter_var($idp_input['client_id'], FILTER_VALIDATE_URL);
    $redirect_uri = filter_var($idp_input['redirect_uri'], FILTER_VALIDATE_URL);
    $state = filter_var($idp_input['state'], FILTER_VALIDATE_REGEXP, ['options' => ['regexp' => '@^[\x20-\x7E]*$@']]);
    $response_type = filter_var($idp_input['response_type'], FILTER_VALIDATE_REGEXP, ['options' => ['regexp' => '@^(id|code)?$@']]);
    $scope = filter_var($idp_input['scope'], FILTER_VALIDATE_REGEXP, ['options' => ['regexp' => '@^([\x21\x23-\x5B\x5D-\x7E]+( [\x21\x23-\x5B\x5D-\x7E]+)*)?$@']]);
    
    verify_client_supplied_data($me, $config, $client_id, $redirect_uri, $state, $response_type, $scope);
    if ($scope === '') { // scope is left empty.
        // Treat empty parameters as if omitted.
        $scope = null;
    }
    
    $client_meta = client_info($client_id);
    
    $code = create_signed_code($config['app_key'], $config['user_url'] . $redirect_uri . $client_id, 5 * 60, $scope);

    $final_redir = $redirect_uri;
    if (strpos($redirect_uri, '?') === false) {
        $final_redir .= '?';
    } else {
        $final_redir .= '&';
    }
    $parameters = array(
        'code' => $code,
        'iss' => $issuer,
        'me' => $config['user_url']
    );
    if ($state !== null) {
        $parameters['state'] = $state;
    }
    $final_redir .= http_build_query($parameters);

    // Optional logging for successful logins.
    //
    // Enabling this on shared hosting may not be a good idea if syslog
    // isn't private and accessible. Enable with caution.
    if (function_exists('syslog') && defined('SYSLOG_SUCCESS') && SYSLOG_SUCCESS === 'I understand') {
        syslog(LOG_INFO, sprintf(
            'IndieAuth: login from %s for %s',
            $_SERVER['REMOTE_ADDR'],
            $me
        ));
    }
    
    // complete login
    $curl = initAgentCurl($final_redir);
    curl_setopt($curl, CURLOPT_FOLLOWLOCATION, false);
    #curl_setopt($curl, CURLOPT_HEADER, true);
    #curl_setopt($curl, CURLOPT_COOKIELIST, '');
    $body = curl_exec($curl);
    curl_setopt($curl, CURLOPT_COOKIELIST, 'FLUSH'); // flush the cookies immediately, don't wait for garbage collection
    $complete_redirect = curl_getinfo($curl, CURLINFO_REDIRECT_URL);
    $cookies_raw = curl_getinfo($curl, CURLINFO_COOKIELIST); #parseCookies($body);
    curl_close($curl);
    $error_code = curl_errno($curl);
    if ($error_code !== 0) {
        $error = curl_error($curl);
        #$info = curl_getinfo($curl);
        throw new Exception("Request to `$final_redir` had error `$error_code $error`");
    }
    $cookies = bakeCookies($cookies_raw);
    
    $result = array(
        'service' => $client_meta,
        'state' => $state,
        'request' => $final_redir,
        'redirect' => $complete_redirect,
    );
    $result = array_merge($result, $parameters);
    $result = array_merge($result, $cookies);
    return $result;
}

/*
 * The parameters override the global auto-detection
 */
function setup(?string $agent_issuer = NULL, ?string $agent_url = NULL)
{
    global $issuer, $app_url;
    if ($agent_issuer !== NULL) {
        $issuer = $agent_issuer;
    }
    if ($agent_url !== NULL) {
        $app_url = $agent_url;
    }
    $pdo = connectToDatabase();

    // checking single user
    $statement = $pdo->prepare('SELECT * FROM logins WHERE app_url = ? AND user_url = ?');
    $statement->execute([$app_url, $app_url]);
    $config = $statement->fetch(PDO::FETCH_ASSOC);
    if ($config === false) {
        $config = null;
    }

    if ($config === null
        || (!$config['app_url'] || $config['app_url'] == '')
        || (!$config['app_key'] || $config['app_key'] == '')
        || (!$config['user_hash'] || $config['user_hash'] == '')
        || (!$config['user_url'] || $config['user_url'] == '')
    ) {
        $config = null;
    }
    if ($config !== null) {
        # this is already configured!
        return;
    }
    
    define('RANDOM_BYTE_COUNT', 32);
    if (function_exists('random_bytes')) {
        $bytes = random_bytes(RANDOM_BYTE_COUNT);
        $strong_crypto = true;
    } elseif (function_exists('openssl_random_pseudo_bytes')) {
        $bytes = openssl_random_pseudo_bytes(RANDOM_BYTE_COUNT, $strong_crypto);
    } else {
        $bytes = '';
        for ($i=0; $i < RANDOM_BYTE_COUNT; $i++) {
            $bytes .= chr(mt_rand(0, 255));
        }
        $strong_crypto = false;
    }
    $app_key = bin2hex($bytes);
    $pass = md5($app_url . $app_key . $app_key);
    
    $pdo = connectToDatabase();
    $lastException = null;
    for ($i = 0; $i < 10; $i++) {
        // We have to prepare inside the loop, https://github.com/teamtnt/tntsearch/pull/126
        $statement = $pdo->prepare('INSERT INTO logins (app_url, app_key, user_hash, user_url) VALUES (?, ?, ?, ?)');
        try {
            $statement->execute([$app_url, $app_key, $pass, $app_url]);
        } catch (PDOException $e) {
            $lastException = $e;
            if ($statement->errorInfo()[1] !== 19) {
                throw $e;
            }
            continue;
        }
        break;
    }
    if ($lastException !== null) {
        throw $e;
    }
}

?>
