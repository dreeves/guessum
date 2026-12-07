<?php

$base_url = 'https://guessum.yootl.es';

# database credentials
$db_user = 'guessum_user';
$db_pass = 'guessum_pass';

# Google OAuth client, from console.cloud.google.com (APIs & Services > Credentials):
# a "Web application" client whose authorized redirect URIs include
# $base_url/oauth2callback.php
$google_client_id = 'GOOGLE_CLIENT_ID';
$google_client_secret = 'GOOGLE_CLIENT_SECRET';

# time limit per question, in seconds
$question_time_limit = 60;

# number of questions in a session
$session_length = 11;

# question numbers on which prediction questions are asked
$pred_ques_pos = array(11);

?>
