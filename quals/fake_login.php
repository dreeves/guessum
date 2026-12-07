<?php

# Log in a fake Google user for the quals: this is oauth2callback.php minus its calls to
# Google, with this request's query params standing in for Google's userinfo response.
# It throws under any web server but PHP's built-in one (which only the qual environment
# uses), so deploying it can't open a backdoor.

if (php_sapi_name() !== 'cli-server') { throw new Exception('fake_login.php is only for quals'); }

require_once(__DIR__ . '/../guessum_lib.php');

login_user($_GET);

?>
