<?php

# Quals (specs the code must satisfy) for Guessum, each phrased as replicata (what's
# done), expectata (what should happen), and, on failure, resultata (what happened
# instead). run.sh runs this inside the qual environment of compose.yml.

require_once(__DIR__ . '/../guessum_lib.php');  # for config and fetch_json; before any output

$fails = 0;

# Report the qual that doing $replicata results in $expectata, which holds iff $ok;
# $resultata says what happened instead
function qual($replicata, $expectata, $ok, $resultata) {
	global $fails;
	if ($ok) {
		print("PASS $expectata\n");
	} else {
		$fails++;
		print("FAIL $expectata\n  replicata: $replicata\n  resultata: $resultata\n");
	}
}

# PHP's displayed errors, warnings, notices, and deprecations look like this
$php_diag = '/(Fatal error|Parse error|Warning|Notice|Deprecated)(<\/b>)?: .*/';
$noise = array();  # the PHP diagnostics found in responses, as "path: diagnostic"

# A web browser, with its own cookies, visiting the app
class Browser {
	public $cookies = array();

	# Request $url (absolute, or relative to $base_url), POSTing $post if it's an array.
	# Return the response as array(status, location, body). Add any PHP diagnostics in it
	# to $noise, unless $crash_ok, i.e., it's supposed to fail loudly.
	function req($url, $post = NULL, $crash_ok = FALSE) {
		global $base_url, $noise, $php_diag;
		$url = preg_match('/^http/', $url) ? $url : "$base_url/$url";
		$ch = curl_init($url);
		curl_setopt_array($ch, array(CURLOPT_RETURNTRANSFER => TRUE, CURLOPT_HEADER => TRUE,
			CURLOPT_COOKIE => http_build_query($this->cookies, '', '; ')));
		if ($post !== NULL) { curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($post)); }
		$raw = curl_exec($ch);
		if ($raw === FALSE) { throw new Exception("Could not fetch $url: " . curl_error($ch)); }
		$head = substr($raw, 0, curl_getinfo($ch, CURLINFO_HEADER_SIZE));
		$body = substr($raw, curl_getinfo($ch, CURLINFO_HEADER_SIZE));
		preg_match_all('/^Set-Cookie: ([^=]+)=([^;\r]*)/mi', $head, $cookies, PREG_SET_ORDER);
		foreach ($cookies as $c) { $this->cookies[$c[1]] = urldecode($c[2]); }
		preg_match('/^Location: ([^\r\n]*)/mi', $head, $location);
		if (!$crash_ok && preg_match($php_diag, $body, $diag)) {
			$noise[] = parse_url($url, PHP_URL_PATH) . ": $diag[0]";
		}
		return array('status' => curl_getinfo($ch, CURLINFO_RESPONSE_CODE),
			'location' => $location ? $location[1] : '', 'body' => $body);
	}
}

# Fake Google userinfo responses. Google user ids ("sub") are strings of ~21 digits.
$alice = array('sub' => '100000000000000000001', 'given_name' => 'Alice', 'family_name' => 'Smith');
$bob = array('sub' => '100000000000000000002', 'given_name' => 'Bob');  # Google allows no last name
$carol = array('sub' => '100000000000000000003', 'given_name' => 'Carol', 'family_name' => 'Jones');
$nameless = array('sub' => '100000000000000000004');
$lucja = array('sub' => '100000000000000000005', 'given_name' => 'Łucja', 'family_name' => '𠮷野');  # outside Latin-1; 𠮷 is 4 bytes of UTF-8
$eve = array('sub' => '100000000000000000006', 'given_name' => '<b>Eve</b>');  # a name that looks like HTML

# Log in to browser $b as the Google user with userinfo $info, via quals/fake_login.php
# (which is oauth2callback.php minus the calls to Google)
function login($b, $info, $crash_ok = FALSE) {
	return $b->req('quals/fake_login.php?' . http_build_query($info), NULL, $crash_ok);
}

# The users row of the Google user with userinfo $info, or FALSE if there's none
function user_row($info) {
	$sth = db_connect()->prepare('SELECT * FROM users WHERE id = ?');
	$sth->execute(array("google:$info[sub]"));
	return $sth->fetch(PDO::FETCH_ASSOC);
}

# Whether response $r sends the visitor to the home page, as question.php does when
# they're logged out
function sends_home($r) {
	global $base_url;
	return $r['status'] == 302 && $r['location'] === $base_url;
}

# Whether response $r shows a question to answer, as question.php does when they're
# logged in
function shows_question($r) {
	return $r['status'] == 200 && preg_match('/name="matchup_id" value="\w+"/', $r['body']) === 1;
}

# Whether response $r is a crash, i.e., a PHP fatal error such as an uncaught exception.
# In production, with display_errors off, PHP makes that an empty HTTP 500; here, with
# it on, PHP shows the error, with HTTP 200.
function crashed($r) {
	return preg_match('/Fatal error(<\/b>)?: +Uncaught/', $r['body']) === 1;
}

# The names on the leaderboard of home page response $r, as HTML, minus their ranks
function board_names($r) {
	preg_match_all('/<td[^>]*align="left">\d+\. (.*?)<\/td>/s', $r['body'], $m);
	return $m[1];
}

# What response $r was, briefly
function brief($r) {
	return "status $r[status], location $r[location], body " . substr(strip_tags($r['body']), 0, 200);
}

# The query params of URL $url
function url_params($url) {
	parse_str((string)parse_url($url, PHP_URL_QUERY), $params);
	return $params;
}

# Play a whole session in browser $b as $who, leaving the bounds of question $blank as
# is ("lower bound" and "upper bound"), as when time runs out. Each step is a qual.
function play_session($b, $who) {
	global $base_url, $session_length, $pred_ques_pos;
	$blank = 3;  # any trivia question number
	$trivia = $session_length - count($pred_ques_pos);
	$sources = array('', 'Wikipedia, <em>Gestation period</em>', 'Wikipedia, <em>Modern Library 100 Best Novels</em>');
	# for each step, how many times it went right and what went wrong otherwise
	$good = array('question' => 0, 'answer' => 0, 'answerjs' => 0, 'calplot' => 0);
	$bad = array('question' => array(), 'answer' => array(), 'answerjs' => array(), 'calplot' => array());
	for ($i = 1; $i <= $session_length; $i++) {
		$r = $b->req('question.php');
		if (!shows_question($r) || strpos($r['body'], "$i of $session_length") === FALSE) {
			$bad['question'][] = "question $i: " . brief($r);
			break;
		}
		$good['question']++;
		preg_match('/name="matchup_id" value="(\w+)"/', $r['body'], $m);
		$bounds = $i == $blank ? array('lower bound', 'upper bound') : array('1', '5,000');
		$r = $b->req('answer.php', array('matchup_id' => $m[1], 'lower_bound' => $bounds[0], 'upper_bound' => $bounds[1]));
		if ($i == $session_length) { break; }  # the last answer leads to the summary, checked below
		if ($r['status'] != 200 || strpos($r['body'], 'Answer:') === FALSE) {
			$bad['answer'][] = "answer $i: " . brief($r);
			continue;
		}
		$good['answer']++;
		preg_match('/src="(scripts\/answer\.js\.php\?id=\w+)"/', $r['body'], $js);
		$jsr = $b->req($js ? $js[1] : 'scripts/answer.js.php');
		preg_match("/var source = '(.*)';/", $jsr['body'], $source);
		if (strpos($jsr['body'], 'var answer = ') === FALSE || strpos($jsr['body'], 'window.location') !== FALSE
				|| preg_match('/=\s*;/', $jsr['body']) || !$source || !in_array($source[1], $sources, TRUE)) {
			$bad['answerjs'][] = "answer.js.php for answer $i: " . substr($jsr['body'], 0, 300);
		} else {
			$good['answerjs']++;
		}
		preg_match('/src="(scripts\/calplot\.js\.php\?id=[^"]*)"/', $r['body'], $js);
		$jsr = $b->req($js ? $js[1] : 'scripts/calplot.js.php');
		if (strpos($jsr['body'], "plotcal('calplot50'") === FALSE || strpos($jsr['body'], 'window.location') !== FALSE) {
			$bad['calplot'][] = "calplot.js.php for answer $i: " . substr($jsr['body'], 0, 300);
		} else {
			$good['calplot']++;
		}
	}
	$what = "$who plays a session, leaving question $blank's bounds as is";
	$steps = array(
		'question' => array($session_length, "Questions 1 through $session_length each show their number and an answer form"),
		'answer' => array($trivia, "Answers 1 through $trivia each reveal the answer"),
		'answerjs' => array($trivia, "Each of those answers' answer.js.php sets every variable, with the category's source, if any"),
		'calplot' => array($trivia, "Each of those answers' calplot.js.php plots $who's calibration"));
	foreach ($steps as $step => list($n, $expectata)) {
		qual($what, $expectata, $good[$step] == $n,
			"$good[$step] of $n went right\n    " . implode("\n    ", $bad[$step]));
	}
	$ok = $r['status'] == 302 && preg_match('/^' . preg_quote("$base_url/summary.php?id=", '/') . '\w+$/', $r['location']);
	qual($what, "Answer $session_length, the prediction question, leads to the session's summary",
		$ok, "status $r[status], location $r[location]");
	$r = $b->req($ok ? $r['location'] : 'summary.php?id=');
	qual($what, "The summary shows the final scores and the $trivia trivia questions",
		$r['status'] == 200 && strpos($r['body'], 'Final Scores') !== FALSE && substr_count($r['body'], 'summary_qbox') == $trivia,
		"status $r[status], location $r[location], " . substr_count($r['body'], 'summary_qbox') . ' questions');
	preg_match('/src="(scripts\/summary\.js\.php\?id=\w+)"/', $r['body'], $js);
	$r = $b->req($js ? $js[1] : 'scripts/summary.js.php');
	qual($what, "The summary's summary.js.php plots the scores and the $trivia trivia questions",
		strpos($r['body'], 'plot_scores(') !== FALSE && substr_count($r['body'], 'plot_intervals(') == $trivia,
		substr($r['body'], 0, 300));
}


#### The home page and login.php

$b = new Browser();
$r = $b->req('');
qual('Visit the home page', 'It loads, with no trace of Facebook',
	$r['status'] == 200 && stripos($r['body'], 'facebook') === FALSE,
	"status $r[status], Facebook mentioned " . substr_count(strtolower($r['body']), 'facebook') . ' times');
$r = $b->req('http://127.0.0.1:8000/');
preg_match('/([^\'"]*login\.php)[^<]*>Start Playing</', $r['body'], $m);
qual('Visit the home page via another host name (as people do via guessum.yootles.com instead of guessum.yootl.es)',
	"Its Start Playing button goes to $base_url/login.php, so the login starts on the host Google sends people back to",
	($m[1] ?? NULL) === "$base_url/login.php", 'button goes to ' . ($m[1] ?? 'nowhere'));

$google_auth = 'https://accounts.google.com/o/oauth2/v2/auth';
$r = $b->req('login.php');
$q = url_params($r['location']);
qual('Visit login.php', "It redirects to Google's OAuth endpoint, $google_auth",
	$r['status'] == 302 && strpos($r['location'], "$google_auth?") === 0,
	"status $r[status], location $r[location]");
qual('Visit login.php', "...asking for a code for our OAuth client, to be sent to oauth2callback.php, for scopes openid and profile",
	($q['client_id'] ?? NULL) === $google_client_id && ($q['response_type'] ?? NULL) === 'code'
		&& ($q['redirect_uri'] ?? NULL) === "$base_url/oauth2callback.php"
		&& !array_diff(array('openid', 'profile'), explode(' ', $q['scope'] ?? '')),
	json_encode($q));
qual('Visit login.php', '...with an unguessable state, to thwart CSRF',
	strlen($q['state'] ?? '') >= 16, 'state ' . ($q['state'] ?? 'missing'));
$q2 = url_params((new Browser())->req('login.php')['location']);
qual('Visit login.php from two browsers', 'They get different states',
	($q['state'] ?? 1) !== ($q2['state'] ?? 1), 'both got ' . ($q['state'] ?? 'no state'));


#### oauth2callback.php's failures (its successes need Google)

$b = new Browser();
$r = $b->req('oauth2callback.php?state=abc&code=xyz', NULL, TRUE);
$what = 'Visit oauth2callback.php without visiting login.php first';
qual($what, 'It fails loudly (crashes; in production, HTTP 500)', crashed($r), brief($r));
$r = $b->req('question.php');
qual($what, '...leaving the visitor logged out (question.php sends them home)', sends_home($r), brief($r));

$b = new Browser();
$b->req('login.php');
$r = $b->req('oauth2callback.php?state=abc&code=xyz', NULL, TRUE);
$what = 'Visit login.php, then oauth2callback.php with a different state';
qual($what, 'It fails loudly (crashes; in production, HTTP 500)', crashed($r), brief($r));
$r = $b->req('question.php');
qual($what, '...leaving the visitor logged out (question.php sends them home)', sends_home($r), brief($r));

$b = new Browser();
$state = url_params($b->req('login.php')['location'])['state'] ?? '';
$r = $b->req("oauth2callback.php?state=$state&error=access_denied");
$what = "Visit login.php, then decline on Google's consent screen, which sends you to oauth2callback.php with error=access_denied";
qual($what, 'It sends the visitor to the home page', sends_home($r), brief($r));
$r = $b->req('question.php');
qual($what, '...logged out (question.php sends them home)', sends_home($r), brief($r));

$b = new Browser();
$state = url_params($b->req('login.php')['location'])['state'] ?? '';
$r = $b->req("oauth2callback.php?state=$state&error=server_error", NULL, TRUE);
$what = 'Visit login.php, then oauth2callback.php with an error other than declining (error=server_error)';
qual($what, 'It fails loudly (crashes; in production, HTTP 500)', crashed($r), brief($r));
$r = $b->req('question.php');
qual($what, '...leaving the visitor logged out (question.php sends them home)', sends_home($r), brief($r));


#### Logging in (via quals/fake_login.php, i.e., oauth2callback.php minus the calls to Google)

$alice_b = new Browser();
$alice_b->req('');
$sid = $alice_b->cookies['PHPSESSID'] ?? '';
login($alice_b, $alice);
$what = 'Visit the home page, then log in as Alice';
qual($what, 'Her session id changes, to thwart session fixation',
	$sid !== '' && ($alice_b->cookies['PHPSESSID'] ?? '') !== $sid,
	"before: $sid, after: " . ($alice_b->cookies['PHPSESSID'] ?? ''));
$row = user_row($alice);
qual($what, 'She gets a users row with id "google:" plus her Google id, and her first and last names',
	$row && $row['first_name'] === 'Alice' && $row['last_name'] === 'Smith', json_encode($row));
$r = $alice_b->req('question.php');
qual($what, "She's logged in (question.php shows her a question)", shows_question($r), brief($r));

$b = new Browser();
$r = login($b, $nameless, TRUE);
$what = "Log in as a Google user whose userinfo lacks given_name";
qual($what, 'It fails loudly (crashes; in production, HTTP 500)', crashed($r), brief($r));
$r = $b->req('question.php');
qual($what, "...creating no users row and leaving the visitor logged out (question.php sends them home)",
	!user_row($nameless) && sends_home($r), 'users row ' . json_encode(user_row($nameless)) . '; question.php: ' . brief($r));

$bob_b = new Browser();
login($bob_b, $bob);
$row = user_row($bob);
qual('Log in as Bob, whose Google account has no last name', 'He gets a users row with a NULL last name',
	$row && $row['first_name'] === 'Bob' && $row['last_name'] === NULL, json_encode($row));

login(new Browser(), $carol);
login(new Browser(), array('given_name' => 'Caroline') + $carol);
$row = user_row($carol);
qual('Log in as Carol, then again after she renames herself Caroline on Google', 'Her users row has her new name',
	$row && $row['first_name'] === 'Caroline' && $row['last_name'] === 'Jones', json_encode($row));


#### Playing

play_session($alice_b, 'Alice');
play_session($bob_b, 'Bob');

$r = (new Browser())->req('');
qual('Alice (Smith) and Bob (no last name) each play a session, then someone visits the home page',
	'The leaderboard lists them as "alice s." and "bob"',
	preg_match('/\d+\. alice s\.</', $r['body']) && preg_match('/\d+\. bob</', $r['body']),
	preg_replace('/\s+/', ' ', strip_tags(strstr($r['body'], '<div id="leaderboard">') ?: 'no leaderboard')));

$r = $alice_b->req("scripts/calplot.js.php?id=google:$alice[sub]");
preg_match_all("/plotcal\('calplot(50|90)', [^,]+, ([^)]+)\)/", $r['body'], $m);
$cal = array_combine($m[1], $m[2]);
qual('Alice plays a session, then loads calplot.js.php',
	'Her plotted 50% and 90% calibrations have moved off where they start (0.3 and 0.5)',
	isset($cal['50'], $cal['90']) && $cal['50'] != 0.3 && $cal['90'] != 0.5, json_encode($cal));

for ($i = 1; $i <= 2; $i++) {
	preg_match('/name="matchup_id" value="(\w+)"/', $alice_b->req('question.php')['body'], $m);
	$alice_b->req('answer.php', array('matchup_id' => $m[1] ?? '', 'lower_bound' => '1', 'upper_bound' => '2'));
}
$r = $alice_b->req('question.php');
$what = 'Alice, having played a session, answers the 2 trivia questions left, then asks for another';
qual($what, 'question.php sends her to index.php?qout=1', $r['status'] == 302 && $r['location'] === "$base_url/index.php?qout=1",
	"status $r[status], location $r[location]");
qual($what, "...which pops up a message saying she's out of questions",
	strpos($alice_b->req('index.php?qout=1')['body'], 'jQuery.facebox(msg)') !== FALSE, 'no popup');


#### Names on the leaderboard

login(new Browser(), $lucja);
$row = user_row($lucja);
qual('Log in as Łucja 𠮷野, whose names have characters outside Latin-1', 'She gets a users row with her names intact',
	$row && $row['first_name'] === 'Łucja' && $row['last_name'] === '𠮷野',
	json_encode($row, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));
login(new Browser(), $eve);

# Łucja and Eve each finish a session, as if they'd played one
$sth = db_connect()->prepare('INSERT INTO sessions SET id = ?, user_id = ?, score = 400, question_num = 11, ts = NOW(), completed = 1');
foreach (array($lucja, $eve) as $info) { $sth->execute(array("session-$info[sub]", "google:$info[sub]")); }

$names = board_names((new Browser())->req(''));
$what = 'Zoë Élan and Jörg Ölund (users from before 2017, in fixtures.sql), Łucja 𠮷野, and <b>Eve</b> each finish a session, then someone visits the home page';
$resultata = 'leaderboard names: ' . implode(' | ', array_unique($names));
qual($what, 'The leaderboard lists Zoë and Jörg, whose names production stores as UTF-8 bytes and as Latin-1 respectively, as "zoë é." and "jörg ö."',
	in_array('zoë é.', $names, TRUE) && in_array('jörg ö.', $names, TRUE), $resultata);
qual($what, '...Łucja as "łucja 𠮷."', in_array('łucja 𠮷.', $names, TRUE), $resultata);
qual($what, '...and Eve as the text "<b>eve</b>", not as a bold "eve"', in_array('&lt;b&gt;eve&lt;/b&gt;', $names, TRUE), $resultata);


#### Logged out

$b = new Browser();
$r = $b->req('question.php');
qual('Visit question.php without logging in', 'It redirects to the home page',
	$r['status'] == 302 && $r['location'] === $base_url, "status $r[status], location $r[location]");
$r = $b->req('scripts/calplot.js.php?id=google:1');
qual('Load calplot.js.php without logging in', 'It redirects to the home page (via JavaScript)',
	strpos($r['body'], "window.location='$base_url'") !== FALSE, substr($r['body'], 0, 300));


#### fetch_json (which oauth2callback.php uses to call Google)

$echo = fetch_json("$base_url/quals/echo.php", array('method' => 'POST',
	'header' => 'Content-Type: application/x-www-form-urlencoded',
	'content' => http_build_query(array('code' => '4/a b&c'))));
qual('POST a form to quals/echo.php via fetch_json', 'The form arrives intact',
	($echo['method'] ?? NULL) === 'POST' && ($echo['post'] ?? NULL) === array('code' => '4/a b&c'), json_encode($echo));
$echo = fetch_json("$base_url/quals/echo.php?status=401", array('header' => 'Authorization: Bearer xyz'));
qual('GET quals/echo.php via fetch_json with a bearer token, getting an HTTP 401',
	"The token arrives, and the error response's JSON comes back", ($echo['authorization'] ?? NULL) === 'Bearer xyz',
	json_encode($echo));
try { fetch_json("$base_url/css/guessum.css", array()); $threw = FALSE; } catch (Exception $e) { $threw = TRUE; }
qual('Fetch a CSS file via fetch_json', 'It fails loudly (throws)', $threw, 'no exception');


####

qual('Do all of the above', 'No response contains a PHP error, warning, notice, or deprecation',
	!$noise, implode("\n    ", array_slice(array_unique($noise), 0, 8)));
print($fails ? "$fails FAILED\n" : "ALL PASSED\n");
exit($fails ? 1 : 0);

?>
