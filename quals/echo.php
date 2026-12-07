<?php

# Describe, as JSON, the request this got, with HTTP status ?status (default 200), for
# quals of fetch_json. Like fake_login.php, it throws outside the qual environment.

if (php_sapi_name() !== 'cli-server') { throw new Exception('echo.php is only for quals'); }

http_response_code(isset($_GET['status']) ? (int)$_GET['status'] : 200);
header('Content-Type: application/json');
print(json_encode(array(
	'method' => $_SERVER['REQUEST_METHOD'],
	'post' => $_POST,
	'authorization' => isset(getallheaders()['Authorization']) ? getallheaders()['Authorization'] : NULL,
)));

?>
