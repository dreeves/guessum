<?php

# Start logging in: send the visitor to Google, which sends them on to oauth2callback.php

require_once('guessum_lib.php');

# random token for oauth2callback.php to check that Google sends back, so no one can
# trick a browser into finishing a login it didn't start (CSRF)
$_SESSION['oauth_state'] = bin2hex(random_bytes(16));

header('Location: https://accounts.google.com/o/oauth2/v2/auth?' . http_build_query(array(
	'client_id' => $google_client_id,
	'redirect_uri' => $google_redirect_uri,
	'response_type' => 'code',
	'scope' => 'openid profile',
	'state' => $_SESSION['oauth_state'],
)));

?>
