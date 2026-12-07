<?php

# The app's config.php in the qual environment, which puts this directory first on PHP's
# include_path (see ../php.ini), so the app finds this before any repo-root config.php.

$base_url = 'http://localhost:8000';

$db_user = 'qualuser';
$db_pass = 'qualpass';

$google_client_id = 'qual-client-id';
$google_client_secret = 'qual-client-secret';

$question_time_limit = 60;
$session_length = 11;
$pred_ques_pos = array(11);

?>
