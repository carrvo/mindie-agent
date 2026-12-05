<?php

require __DIR__ . '/agent.php';
require __DIR__ . '/vendor/autoload.php';

/*
 * See https://github.com/microformats/php-mf2
 */
function mf2(string $resource_uri, ?string $access_token)
{
    #$authorization_header = "Authorization: Bearer $access_token";
    $curl = initAgentCurl($resource_uri);
    //curl_setopt($curl, CURLOPT_FOLLOWLOCATION, false); // to disable redirects
    if ($access_token !== NULL && $access_token !== '') {
        curl_setopt($curl, CURLOPT_HTTPAUTH, CURLAUTH_BEARER);
        curl_setopt($curl, CURLOPT_XOAUTH2_BEARER, $access_token);
        #curl_setopt($curl, CURLOPT_HTTPHEADER, array($authorization));
        curl_setopt($curl, CURLOPT_COOKIE, "oauth_token=$access_token");
    }
    $body = curl_exec($curl);
    curl_close($curl);
    $transport_code = curl_errno($curl);
    if ($transport_code !== 0) {
        $error = curl_error($curl);
        throw new Exception("Request to `$resource_uri` had transport error `$transport_code $error`");
    }
    $http_code = curl_getinfo($curl, CURLINFO_HTTP_CODE);
    if (!in_array($http_code, [200, 201, 202, 203, 204, 205, 206, 207, 208, 226])) {
        throw new Exception("Request to `$resource_uri` had HTTP `$http_code`: $body");
    }
    $parsed = Mf2\parse($body, $resource_uri);
    return $parsed;
}

setup();
#error_log('[MIndie-Agent:info] '."end setup");
$method = filter_input(INPUT_SERVER, 'REQUEST_METHOD', FILTER_VALIDATE_REGEXP, ['options' => ['regexp' => '@^[!#$%&\'*+.^_`|~0-9a-z-]+$@i']]);
$resource = null;
if ($method === 'POST') {
    try {
        $resource_uri = filter_input(INPUT_POST, 'url', FILTER_VALIDATE_URL);
        $login_page = filter_input(INPUT_POST, 'login', FILTER_VALIDATE_URL);
        $login_field = filter_input(INPUT_POST, 'field', FILTER_VALIDATE_REGEXP, ['options' => ['regexp' => '@^[0-9a-z_-]+$@i']]);
        # Required - call the login with your target's information or create your own login function.
        $idp_request = login($login_page, $login_field);
        # Recommended - some logins will have intermediate redirects,
        # use this to follow them until they point to the app
        $idp_request = followRedirectsToApp($idp_request);
        # Required - authenticate the login redirect. This will need to point to your IDP component.
        $auth = authenticate($idp_request);
        # Optional - request the desired resource.
        # This example utilizes microformats (https://github.com/microformats/php-mf2)
        # and expects that it authenticated against MIndie-Client (https://github.com/carrvo/mindie-client).
        $resource = mf2($auth['redirect'], $auth['oauth_token']['value']);
    }
    catch (Exception $ex) {
        $resource = $ex->getMessage();
    }
}

?><!doctype html>
<html>
    <head>
        <title></title>
        <style>
h1{text-align:center;margin-top:3%;}
body {text-align:center;}
fieldset, pre {width:400px; margin-left:auto; margin-right:auto;margin-bottom:50px; background-color:#FFC; min-height:1em;}

.form-login{ 
margin-left:auto;
width:300px;
margin-right:auto;
text-align:center;
margin-top:20px;
border:solid 1px black;
padding:20px;
}
.form-line{ margin:5px 0 0 0;}
.submit{width:100%}
.yellow{background-color:#FFC}

        </style>
    </head>
    <body>
        <form method="POST" action="">
            <h1>Resource</h1>
            <div class="form-login">
                <p class="form-line">
                    Logging in as:<br />
                    <span class="yellow"><?php echo htmlspecialchars(getAppUrl()); ?></span>
                </p>
                <div class="form-line">
                    <label for="url">URL:</label><br />
                    <input type="url" name="url" id="url" />
                </div>
                <div class="form-line">
                    <label for="login">Login:</label><br />
                    <input type="url" name="login" id="login" />
                </div>
                <div class="form-line">
                    <label for="field">Login Field:</label><br />
                    <input type="text" name="field" id="field" />
                </div>
                <div class="form-line">
                    <input class="submit" type="submit" name="submit" value="Submit" />
                </div>
            </div>
        </form>
        <?php if ($auth) : ?>
        <blockquote>
            <?php echo htmlspecialchars($auth['redirect']) ?>
        </blockquote>
        <?php endif ?>
        <?php if ($resource) : ?>
        <blockquote>
            <?php echo var_dump($resource) ?>
        </blockquote>
        <?php endif ?>
        <?php if ($auth) : ?>
        <iframe src="<?php echo htmlspecialchars($auth['redirect']) ?>"></iframe>
        <?php endif ?>
    </body>
</html>
