<?php

# Finish logging in: Google sends the visitor here from login.php with a one-time code,
# which we trade for an access token, which we trade for their Google user id and name

require_once('guessum_lib.php');

insist(isset($_SESSION['oauth_state'], $_GET['state']) && hash_equals($_SESSION['oauth_state'], $_GET['state']),
	'OAuth state mismatch');
unset($_SESSION['oauth_state']);

# the visitor declined on Google's consent screen, so back to the home page with them
if (($_GET['error'] ?? NULL) === 'access_denied') {
	header("Location: $base_url");
	exit;
}

insist(isset($_GET['code']), 'Google sent no code: ' . json_encode($_GET));

$token = fetch_json('https://oauth2.googleapis.com/token', array(
	'method' => 'POST',
	'header' => 'Content-Type: application/x-www-form-urlencoded',
	'content' => http_build_query(array(
		'code' => $_GET['code'],
		'client_id' => $google_client_id,
		'client_secret' => $google_client_secret,
		'redirect_uri' => $google_redirect_uri,
		'grant_type' => 'authorization_code',
	)),
));
insist(isset($token['access_token']), 'Google sent no access token: ' . json_encode($token));

login_user(fetch_json('https://openidconnect.googleapis.com/v1/userinfo',
	array('header' => "Authorization: Bearer $token[access_token]")));

header("Location: $base_url/question.php");

?>
