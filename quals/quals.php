<?php

# Quals (specs the code must satisfy) for Guessum, each phrased as replicata (what's
# done), expectata (what should happen), and, on failure, resultata (what happened
# instead). run.sh runs this inside the qual environment of compose.yml.

require_once(__DIR__ . '/../guessum_lib.php');  # for config and fetch_json; before any output
require_once(__DIR__ . '/chromium.php');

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

# The rows of the HTML tables in $html, each as an array of its cells' text
function table_rows($html) {
	preg_match_all('/<tr[^>]*>(.*?)<\/tr>/s', $html, $trs);
	return array_map(function ($tr) {
		preg_match_all('/<td[^>]*>(.*?)<\/td>/s', $tr, $tds);
		return array_map(function ($td) { return trim(html_entity_decode(strip_tags($td), ENT_QUOTES, 'UTF-8')); }, $tds[1]);
	}, $trs[1]);
}

# The <meta> tags of response $r, as each one's property (or name) => its content
function metas($r) {
	$doc = new DOMDocument();
	libxml_use_internal_errors(TRUE);  # the HTML needn't be valid
	$doc->loadHTML($r['body']);
	$metas = array();
	foreach ($doc->getElementsByTagName('meta') as $m) {
		$metas[$m->getAttribute('property') ?: $m->getAttribute('name')] = $m->getAttribute('content');
	}
	return $metas;
}

# The width, height, and type of the image that response $r is, as getimagesizefromstring
# gives them, or FALSE if it's not an image
function image_info($r) {
	return $r['status'] == 200 ? getimagesizefromstring($r['body']) : FALSE;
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


#### Link previews and icons

$r = (new Browser())->req('');
$meta = metas($r);
$what = 'Visit the home page';
$resultata = json_encode($meta, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
qual($what, 'Its link preview (Open Graph tags) has a title, a type, a description, an image, and a URL, those last two absolute',
	($meta['og:title'] ?? '') !== '' && ($meta['og:type'] ?? '') !== '' && ($meta['og:description'] ?? '') !== ''
		&& strpos($meta['og:image'] ?? '', "$base_url/") === 0 && strpos($meta['og:url'] ?? '', $base_url) === 0,
	$resultata);
qual($what, '...and a Twitter card tag saying to show the image large', ($meta['twitter:card'] ?? NULL) === 'summary_large_image',
	$resultata);
$img = image_info((new Browser())->req($meta['og:image'] ?? 'no-og-image'));
qual("Fetch the home page's link preview image",
	"It's a PNG or JPEG at least 1200 pixels wide, 1.91 times as wide as tall, as link previews like",
	$img && in_array($img[2], array(IMAGETYPE_PNG, IMAGETYPE_JPEG), TRUE) && $img[0] >= 1200 && abs($img[0]/$img[1] - 1.91) < 0.01,
	json_encode($img));
preg_match('/<link\b(?=[^>]*\brel="icon")[^>]*\bhref="([^"]*)"/', $r['body'], $m);
$img = image_info((new Browser())->req($m[1] ?? 'no-icon-link'));
qual("Visit the home page, then fetch the icon its <link rel=\"icon\"> names, as Google's search results do",
	"It's an icon", $img && $img[2] === IMAGETYPE_ICO, ($m[1] ?? 'no icon link') . ': ' . json_encode($img));
$img = image_info((new Browser())->req('favicon.ico'));
qual('Fetch /favicon.ico, as browsers do for every page', "It's an icon", $img && $img[2] === IMAGETYPE_ICO, json_encode($img));
$img = image_info((new Browser())->req('apple-touch-icon.png'));
qual('Fetch /apple-touch-icon.png, as iPhones do for a page saved to the home screen', "It's a 180×180 PNG",
	$img && $img[2] === IMAGETYPE_PNG && $img[0] == 180 && $img[1] == 180, json_encode($img));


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


#### Scoring

# normalized_score's points for player 1, whose interval is [$a1, $b1], against player 2,
# whose interval is [$a2, $b2], when both are 50% sure of the year the aerosol can was
# invented (1926); or, if it throws, what it threw
function aerosol_points($a1, $b1, $a2, $b2) {
	try { return normalized_score($a1, $b1, $a2, $b2, 0.5, 1926); }
	catch (Throwable $e) { return get_class($e) . ': ' . $e->getMessage(); }
}
$what = 'Score a matchup on the year the aerosol can was invented (1926), at 50% confidence, where ';
$p = aerosol_points(1900, 1950, 1800, 2000);
qual($what . 'player 1 says 1900 to 1950 and player 2 says 1800 to 2000',
	'Player 1 gets 80 points, 100 × 200/(50+200), the interval widths being their losses', is_numeric($p) && $p == 80, var_export($p, TRUE));
$p = aerosol_points(1926, 1926, 1900, 1950);
qual($what . 'player 1 says exactly 1926 (a zero-width interval) and player 2 says 1900 to 1950',
	'Player 1 gets all 100 points', is_numeric($p) && $p == 100, var_export($p, TRUE));
$p = aerosol_points(1926, 1926, 1926, 1926);
qual($what . 'both players say exactly 1926', "It's a tie: player 1 gets 50 points, as does player 2",
	is_numeric($p) && $p == 50, var_export($p, TRUE));

$carol_b = new Browser();
login($carol_b, $carol);
preg_match('/name="matchup_id" value="(\w+)"/', $carol_b->req('question.php')['body'], $m);
$matchup_id = $m[1] ?? '';
# make the question the aerosol can's, and her opponent's interval exactly 1926 to 1926
$dbh = db_connect();
$dbh->prepare("INSERT INTO responses SET user_id = 'legacy-1', question_id = 'inven-ArslCn', level = 0.5,
	lower_bound = 1926, upper_bound = 1926, in_interval = 1, ts = NOW()")->execute();
$dbh->prepare("UPDATE matchups SET question_id = 'inven-ArslCn', level = 0.5, response2_id = ? WHERE id = ?")
	->execute(array($dbh->lastInsertId(), $matchup_id));
$r = $carol_b->req('answer.php', array('matchup_id' => $matchup_id, 'lower_bound' => '1926', 'upper_bound' => '1926'), TRUE);
$matchup = get_matchup_info($matchup_id);
qual('Carol answers the aerosol can question with exactly 1926, against an opponent who said exactly 1926 too',
	"It's a tie: she gets 50 points, with no crash or PHP diagnostics",
	$r['status'] == 200 && !preg_match($php_diag, $r['body']) && $matchup && $matchup['score'] == 50,
	'score ' . ($matchup['score'] ?? 'missing') . '; ' . brief($r));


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


#### The full high score list

# Jörg finishes 50 more sessions, all on 2015-06-01, scoring 1 through 50
$sth = db_connect()->prepare("INSERT INTO sessions SET id = ?, user_id = 'legacy-2', score = ?, question_num = 11, ts = '2015-06-01', completed = 1");
for ($i = 1; $i <= 50; $i++) { $sth->execute(array("legacy-2-session-$i", $i)); }
$finished = (int)db_connect()->query('SELECT COUNT(*) FROM sessions WHERE completed = 1')->fetchColumn();

$r = (new Browser())->req('');
$alltime = table_rows(strstr($r['body'], 'All-Time High Scorers') ?: '');
$what = "Jörg Ölund (a user from before 2017) finishes 50 more sessions, making $finished finished sessions in all, then someone visits the home page";
qual($what, 'Its all-time list shows the top 50', count($alltime) == 50, count($alltime) . ' rows');
qual($what, '...and links to the full list, highscores.php', preg_match('/href="([^"]*\/)?highscores\.php"/', $r['body']) === 1,
	'no link to highscores.php');

$r = (new Browser())->req('highscores.php');
$rows = table_rows($r['body']);
$texts = array_map(function ($row) { return implode(' | ', $row); }, $rows);
$scores = array_map(function ($row) { return (float)current(array_filter($row, 'is_numeric')); }, $rows);
$sorted = $scores;
rsort($sorted);
$what = "Jörg Ölund finishes 50 more sessions, making $finished finished sessions in all, then someone visits highscores.php";
$resultata = brief($r) . "\n    rows: " . implode("\n      ", array_slice($texts, 0, 8));
qual($what, "It lists all $finished, highest score first", count($rows) == $finished && $scores === $sorted, $resultata);
qual($what, '...each with the date it ended, such as Zoë Élan\'s 600 points on 2016-05-01 (in fixtures.sql)',
	$rows && count(preg_grep('/\b\d{4}-\d\d-\d\d\b/', $texts)) == count($rows)
		&& preg_grep('/zoë é\..*\b600\b.*\b2016-05-01\b/', $texts), $resultata);
$top = array_column(get_leaders(50), 'score');
$all = array_column(get_leaders(), 'score');
qual('Ask get_leaders for the top 50 finished sessions, as the home page does, and for all of them, as highscores.php does',
	"The first gives only the top 50 (so the home page fetches no more than it shows), the second's first 50",
	count($top) == 50 && $top === array_slice($all, 0, 50), count($top) . ' sessions, scoring ' . implode(', ', array_slice($top, 0, 60)));

# Jörg finishes 3 more sessions: 2 in the past day, scoring 1 and 2, and 1 just over a day ago, scoring 1000
$sth = db_connect()->prepare("INSERT INTO sessions SET id = ?, user_id = 'legacy-2', score = ?, question_num = 11, ts = NOW() - INTERVAL ? HOUR, completed = 1");
foreach (array(array(1, 23), array(2, 23), array(1000, 25)) as list($score, $hours)) { $sth->execute(array("legacy-2-recent-$score", $score, $hours)); }
$today = db_connect()->query('SELECT score FROM sessions WHERE completed = 1 AND ts >= NOW() - INTERVAL 1 DAY ORDER BY score DESC')->fetchAll(PDO::FETCH_COLUMN);
$r = (new Browser())->req('');
$listed = array_column(table_rows(strstr(strstr($r['body'], "Today's High Scorers") ?: '', 'All-Time High Scorers', TRUE) ?: ''), 1);
qual('Jörg Ölund finishes 3 more sessions, 2 in the past day, scoring 1 and 2, and 1 just over a day ago, scoring 1000, then someone visits the home page',
	"Its list of today's high scorers shows the past day's top 5 (of " . count($today) . ')',
	$listed == array_slice($today, 0, 5), 'listed: ' . implode(', ', $listed) . '; the past day\'s: ' . implode(', ', $today));


#### How pages look, as a browser (headless Chromium) lays them out

# JavaScript that waits till the page is still (a frame drawn, and no jQuery animations
# running, like the answer page's reveal), then describes it: its URL, its layout's width
# (a phone's, if the page has a viewport tag, else 980 pixels), how wide its content is,
# and each visible element with text of its own (as an input's value is), except in the
# logo, as the text's first 30 characters, its font size in pixels, its contrast ratio with
# what's behind it, its text-transform (as uppercase makes it), and the font size and
# contrast ratio it had on the 2010 site (see olds); also how far the edges of each popup
# (as facebox shows) are from the window's left and right edges, the texts of any two of a
# plot's axis labels less than 4 pixels apart, the stylesheets linked after a script, each
# plot's id, its width, and how many x-axis labels it has; the tops and bottoms of the
# sidebar's boxes and of the summary's plots; how each text field's border contrasts with
# what's inside and outside it (the lesser ratio), and how the borders of the text fields
# and of the sidebar's boxes do, each with its id or class; the tops of the rows of each
# high score table; and the top, right, and bottom edges of band 2 and of its text, the
# tagline
$describe = <<<'JS'
new Promise(r => requestAnimationFrame(() => requestAnimationFrame(r))).then(() => new Promise(r => {
	const t = setInterval(() => window.jQuery && jQuery(':animated').length || (clearInterval(t), r()), 50);
})).then(() => {
	const rgb = c => c.match(/[\d.]+/g).map(Number);  // "rgba(26, 76, 163, 0.5)" → [26, 76, 163, 0.5]
	const luminance = c => c.slice(0, 3).map(v => v / 255).map(v => v <= 0.03928 ? v / 12.92 : ((v + 0.055) / 1.055) ** 2.4)
		.reduce((sum, v, i) => sum + v * [0.2126, 0.7152, 0.0722][i], 0);
	const ratio = (c1, c2) => { const [l1, l2] = [luminance(c1), luminance(c2)].sort((a, b) => b - a); return (l1 + 0.05) / (l2 + 0.05); };
	const behind = e => {  // the first opaque background color at or above element e, if any, else white
		for (; e; e = e.parentElement) { const c = rgb(getComputedStyle(e).backgroundColor); if (c[3] !== 0) return c; }
		return [255, 255, 255];
	};
	// The 2010 site's font sizes (in pixels) and contrast ratios (to 2 decimal places), per
	// its stylesheets, for text in elements matching each selector, the first that the text's
	// element or an ancestor matches: black on near-white (#FFFFFD), 20.97:1, but for links'
	// blue (#0000EE), 9.39:1; band 2's and the buttons' white on blue (#1a4ca3), 8.06:1; the
	// answer's red (#bb0000), 6.74:1; black on white in the sidebar's boxes, 21:1; the
	// sidebar's and the answer form's white on light blue (#8CA3D1), 2.54:1; and the gray
	// (#B8B8B8) of the fields' "lower bound" and "upper bound", 1.98:1
	const oldSizes = [['#sidepane .tickLabel, .summary_flot_plots .tickLabel', 10], ['.tickLabel', 14],
		['.countdown_amount, .score', 28], ['.question_num', 20], ['.hasCountdown', 14], ['#sidebar', 18], ['.calplot_text', 11],
		['#sidepane, .question, .level, .answer, .mybutton, .mybutton_wide, .revealedanswer', 20], ['.plot_title', 16],
		['.summary_qbox, #band2, #tooltip', 12], ['body', 14]];
	const oldContrasts = [['.answer input', 1.98], ['.score, .question_num, .hasCountdown', 21], ['#sidebar, .answer', 2.54],
		['.mybutton, .mybutton_wide, #band2', 8.06], ['.revealedanswer', 6.74], ['a', 9.39], ['body', 20.97]];
	const olds = (table, e) => table.find(([selector]) => e.closest(selector))[1];
	const texts = [];
	for (const e of document.querySelectorAll('body *')) {
		const s = getComputedStyle(e);
		const own = e.matches('input[type=text]') ? e.value : [...e.childNodes].filter(n => n.nodeType === 3).map(n => n.textContent).join('');
		const text = own.replace(/\s+/g, ' ').trim();
		if (!text || s.visibility !== 'visible' || !e.getClientRects().length || e.closest('#logo')) continue;
		const size = parseFloat(s.fontSize);
		texts.push({text: text.slice(0, 30), size, contrast: ratio(rgb(s.color), behind(e)),
			transform: s.textTransform, oldSize: olds(oldSizes, e), oldContrast: olds(oldContrasts, e)});
	}
	const extent = e => { const r = document.createRange(); r.selectNodeContents(e); return r.getBoundingClientRect(); };
	const gap = (a1, a2, b1, b2) => Math.max(a1, b1) - Math.min(a2, b2);  // between spans a1–a2 and b1–b2, negative if they overlap
	const crowded = [];
	for (const plot of document.querySelectorAll('.tickLabels')) {
		const labels = [...plot.querySelectorAll('.tickLabel')].filter(e => e.textContent.trim()).map(e => [e.textContent, extent(e)]);
		labels.forEach(([t1, a], i) => labels.slice(i + 1).forEach(([t2, b]) => {
			if (gap(a.left, a.right, b.left, b.right) < 4 && gap(a.top, a.bottom, b.top, b.bottom) < 4) crowded.push(`"${t1}" and "${t2}"`);
		}));
	}
	const box = e => e.getBoundingClientRect();
	const plots = [...document.querySelectorAll('.tickLabels')].map(t => t.parentElement).map(p => ({id: p.id, width: box(p).width,
		xlabels: [...p.querySelectorAll('.tickLabel')].filter(e => e.style.textAlign === 'center' && e.textContent.trim()).length}));
	const outline = e => { const c = rgb(getComputedStyle(e).borderTopColor); return Math.min(ratio(c, behind(e)), ratio(c, behind(e.parentElement))); };
	return {url: location.href, width: innerWidth, contentWidth: document.documentElement.scrollWidth, texts,
		popups: [...document.querySelectorAll('#facebox table')].map(e => e.getBoundingClientRect()).map(r => [r.left, innerWidth - r.right]),
		crowded, lateStyles: [...document.querySelectorAll('link[rel=stylesheet]')].map(l => [l, document.querySelector('script')])
			.filter(([l, s]) => s && s.compareDocumentPosition(l) & Node.DOCUMENT_POSITION_FOLLOWING).map(([l]) => l.getAttribute('href')),
		plots, boxes: [...document.querySelectorAll('#sidebar .score, #sidebar .question_num, #sidebar .hasCountdown')].map(box).map(r => [r.top, r.bottom]),
		summaryPlots: [...document.querySelectorAll('.summary_flot_plots')].map(box).map(r => [r.top, r.bottom]),
		fields: [...document.querySelectorAll('input[type=text]')].map(outline),
		outlines: [...document.querySelectorAll('input[type=text], #sidebar .score, #sidebar .question_num, #sidebar .hasCountdown')]
			.map(e => [e.id || e.className, outline(e)]),
		rows: [...document.querySelectorAll('#leaderboard table, #content > table')].map(t => [...t.rows].map(r => box(r).top)),
		tagline: [box, extent].map(f => f(document.getElementById('band2'))).map(r => [r.top, r.right, r.bottom])};
})
JS;

# Describe (as $describe does) each page on a phone 320 pixels wide, WCAG's width for
# reflow, and on a laptop, as a visitor, as Dana playing her first questions (typing her
# answers), and as Alice looking at the summary of her finished session
$dana = array('sub' => '100000000000000000007', 'given_name' => 'Dana', 'family_name' => 'Ito');
$dana_b = new Browser();
login($dana_b, $dana);
$alice_session = db_connect()->query("SELECT id FROM sessions WHERE user_id = 'google:$alice[sub]' AND completed = 1")->fetchColumn();
$chromium = new Chromium();
$urls = array('the home page' => '', 'index.php?qout=1' => 'index.php?qout=1', 'highscores.php' => 'highscores.php',
	'question.php' => 'question.php', 'answer.php' => 'answer.php', 'summary.php' => "summary.php?id=$alice_session");
# Describe page $page in tab $tab, insisting the tab shows it, not wherever a redirect went
$look = function ($tab, $page) use ($chromium, $describe, $base_url, $urls) {
	$d = $chromium->run($tab, $describe);
	insist($d['url'] === "$base_url/$urls[$page]", "The browser shows $d[url], not $page");
	return $d;
};
# Visit each page in new tabs $width pixels wide (a phone's, if $phone), as a visitor, as
# Dana playing a question (typing 1 and 2 as her answer), and as Alice looking at the summary
# of her finished session; return each page's description, and each page's tab (page => tab)
$visit = function ($width, $phone) use ($chromium, $look, $base_url, $urls, $dana_b, $alice_b) {
	$go = fn($tab, $page) => $chromium->load($tab, 'location.href = ' . json_encode("$base_url/$urls[$page]"));
	$seen = $tabs = array();
	foreach (array('the home page', 'index.php?qout=1', 'highscores.php') as $page) {
		$tabs[$page] = $chromium->tab($width, $phone);
		$go($tabs[$page], $page);
		$seen[$page] = $look($tabs[$page], $page);
	}
	$tab = $chromium->tab($width, $phone, $dana_b->cookies);
	$go($tab, 'question.php');
	$seen['question.php'] = $look($tab, 'question.php');
	$chromium->run($tab, 'lower_bound.focus()');
	$chromium->type($tab, '1');
	$chromium->run($tab, 'upper_bound.focus()');
	$chromium->type($tab, '2');
	$chromium->load($tab, "document.querySelector('#answer_form .mybutton').click()");
	$seen['answer.php'] = $look($tab, 'answer.php');
	$tabs['question.php'] = $tabs['answer.php'] = $tab;
	$tabs['summary.php'] = $chromium->tab($width, $phone, $alice_b->cookies);
	$go($tabs['summary.php'], 'summary.php');
	$seen['summary.php'] = $look($tabs['summary.php'], 'summary.php');
	return array($seen, $tabs);
};
$looks = array();  # page => device => description
$tabs = array();  # page => device => the tab showing it
$typed = array();  # device => the interval answer.php shows, after typing 1 and 2
foreach (array('a phone' => array(320, TRUE), 'a laptop' => array(1280, FALSE)) as $device => list($width, $phone)) {
	list($seen, $seen_tabs) = $visit($width, $phone);
	foreach ($seen as $page => $d) { $looks[$page][$device] = $d; }
	foreach ($seen_tabs as $page => $tab) { $tabs[$page][$device] = $tab; }
	$typed[$device] = $chromium->run($tabs['answer.php'][$device], '[a1, b1]');
}
# Visit each page so in a window 790 pixels wide, the 2010 site's width (its layout's, which was fixed)
list($at_790, $tabs_790) = $visit(790, FALSE);
# Narrow the laptop's window to 320 pixels, as zooming to 400% does, on the pages with plots
foreach (array('answer.php', 'summary.php') as $page) {
	$chromium->size($tabs[$page]['a laptop'], 320, FALSE);
	$looks[$page]['a laptop narrowed to 320 pixels'] = $look($tabs[$page]['a laptop'], $page);
}
# Replot answer.php's plots, two frames after a resize, with huge numbers:
# intervals of 2,250,000 to 3,000,000 and 2,500,000 to 3,750,000, an answer of 2,800,000, and
# a round's score of 100 to 0; describe it so at each of several widths
$huge = "new Promise(r => requestAnimationFrame(() => requestAnimationFrame(r))).then(() => {"
	. " plot_intervals('plot_placeholder', 2250000, 3000000, 2500000, 3750000, 2800000, true, true, 0, 1);"
	. " plot_scores('revealed_score', 100, 0, 110); })";
$huges = array();  # window => description
$windows = array('a phone 320 pixels wide' => array(320, TRUE), 'a phone 390 pixels wide' => array(390, TRUE),
	'a window 720 pixels wide' => array(720, FALSE), 'a window 1280 pixels wide' => array(1280, FALSE));  # window => its width, and whether it's a phone's
foreach ($windows as $window => list($width, $phone)) {
	$chromium->size($tabs['answer.php']['a phone'], $width, $phone);
	$chromium->run($tabs['answer.php']['a phone'], $huge);
	$huges[$window] = $look($tabs['answer.php']['a phone'], 'answer.php');
}
# Replot answer.php's intervals plot with every number 70,000,000,000,000, as when both
# players give the answer exactly, two frames after a resize, and describe it so at each of
# the widths above
$equals = array();  # window => description
foreach ($windows as $window => list($width, $phone)) {
	$chromium->size($tabs['answer.php']['a phone'], $width, $phone);
	$chromium->run($tabs['answer.php']['a phone'], "new Promise(r => requestAnimationFrame(() => requestAnimationFrame(r))).then(() =>"
		. " plot_intervals('plot_placeholder', 7e13, 7e13, 7e13, 7e13, 7e13, true, true, 0, 1))");
	$equals[$window] = $look($tabs['answer.php']['a phone'], 'answer.php');
}
# Answer a question as Dana in a window 230 pixels wide (as a 690-pixel window zoomed to
# 300% is), narrower than WCAG's 320, noting any JavaScript errors; 3 seconds after
# submitting, see whether jQuery is still animating, whether the answer's info (with the
# Next button) shows, any errors, and how wide each plot is drawn (if at all), of how wide
# its div is
$tab = $chromium->tab(230, FALSE, $dana_b->cookies);
$chromium->send('Page.addScriptToEvaluateOnNewDocument', array('source' => 'window.errors = []; addEventListener("error", e => errors.push(e.message));'), $tab);
$chromium->load($tab, 'location.href = ' . json_encode("$base_url/question.php"));
$chromium->run($tab, 'lower_bound.focus()');
$chromium->type($tab, '1');
$chromium->run($tab, 'upper_bound.focus()');
$chromium->type($tab, '2');
$chromium->load($tab, "document.querySelector('#answer_form .mybutton').click()");
$drawn = "['plot_placeholder', 'revealed_score', 'session_score', ...[...Array(10).keys()].map(i => 'summary_plot_q' + i)]"
	. ".filter(id => document.getElementById(id)).map(id => id + ': ' + (document.querySelector('#' + id + ' canvas') || {width: 'none'}).width"
	. " + ' of ' + jQuery('#' + id).width())";
$small = $chromium->run($tab, "new Promise(r => setTimeout(r, 3000)).then(() => ({animating: jQuery(':animated').length,"
	. " info: getComputedStyle(revealed_info).visibility, errors, drawn: $drawn}))");
# Narrow the laptop's summary.php (now 320 pixels wide) to 230 pixels, and see how wide each plot is drawn
$chromium->size($tabs['summary.php']['a laptop'], 230, FALSE);
$look($tabs['summary.php']['a laptop'], 'summary.php');
$small_summary = $chromium->run($tabs['summary.php']['a laptop'], $drawn);
$pages = implode(', ', array_keys($looks));

# The things in list $bad, as a qual's resultata: one per line, at most 10
function listing($bad) {
	$bad = array_unique($bad);
	return implode("\n    ", array_slice($bad, 0, 10)) . (count($bad) > 10 ? "\n    ..." : '');
}
$what = "Look at each page ($pages) on a phone and on a laptop, and at answer.php and summary.php on a laptop narrowed to 320 pixels";
$bad = array();
foreach ($looks as $page => $by_device) {
	foreach ($by_device as $device => $d) {
		foreach ($d['crowded'] as $pair) { $bad[] = "$page on $device: $pair"; }
	}
}
qual($what, "No two of a plot's axis labels are less than 4 pixels apart", !$bad, listing($bad));
$bad = array();
foreach ($looks as $page => $by_device) {
	foreach ($by_device as $device => $d) {
		foreach ($d['plots'] as $p) { if ($p['xlabels'] < 2) { $bad[] = "$page on $device: #$p[id] has $p[xlabels]"; } }
	}
}
qual($what, "Each plot's x-axis has at least 2 labels, to show its scale", !$bad, listing($bad));
$bad = array();
foreach ($looks as $page => $by_device) {
	foreach (array_filter($by_device, fn($d) => $d['boxes']) as $device => $d) {
		$heights = array_map(fn($b) => $b[1] - $b[0], $d['boxes']);
		if (max($heights) - min($heights) > 1) {
			$bad[] = "$page on $device: tops and bottoms " . implode(', ', array_map(fn($b) => vsprintf('%.0f–%.0f', $b), $d['boxes']));
		}
	}
}
qual($what, "The sidebar's boxes (time left, total score, and question) are all the same height", !$bad, listing($bad));
$bad = array();
foreach ($looks['summary.php'] as $device => $d) {
	foreach ($d['summaryPlots'] as $i => $a) {
		foreach (array_slice($d['summaryPlots'], $i + 1) as $b) {
			if ($a[0] < $b[1] && $b[0] < $a[1] && abs($a[0] - $b[0]) > 1) { $bad[] = sprintf('on %s: plots %.0f and %.0f pixels down', $device, $a[0], $b[0]); }
		}
	}
}
qual('Look at summary.php on a phone and on a laptop', "Its questions' plots that sit side by side line up", !$bad, listing($bad));
$fields = array_map(fn($d) => $d['fields'], $looks['question.php']);
qual('Look at question.php on a phone and on a laptop',
	"Its 2 text fields' borders contrast at least 3:1 with what's inside and outside them, as WCAG AA requires of a field's outline",
	array_map('count', $fields) === array('a phone' => 2, 'a laptop' => 2) && min(array_merge(...array_values($fields))) >= 3, json_encode($fields));
$bad = array();
foreach ($looks as $page => $by_device) {
	foreach ($by_device['a laptop']['lateStyles'] as $href) { $bad[] = "$page: $href"; }
}
qual($what, "Each links its stylesheets before its scripts, so that scripts measuring the page (like the plots') measure it as styled",
	!$bad, 'stylesheets after a script: ' . listing($bad));

$bad = array();
foreach ($huges as $window => $d) {
	foreach ($d['crowded'] as $pair) { $bad[] = "on $window: $pair are less than 4 pixels apart"; }
	foreach ($d['plots'] as $p) {
		if ($p['xlabels'] < ($d['width'] >= 720 ? 2 : 1)) { $bad[] = "on $window: #$p[id] has $p[xlabels] x-axis labels"; }
	}
}
qual('On answer.php, replot the plots with huge numbers (intervals in the millions, and a score of 100 to 0), on phones 320 and 390 pixels wide and in windows 720 and 1280 pixels wide',
	'No two axis labels are less than 4 pixels apart, and each plot keeps an x-axis label (2 in the windows)',
	!$bad, listing($bad));

$bad = array();
foreach ($equals as $window => $d) {
	$xlabels = array_column($d['plots'], 'xlabels', 'id');  # plot's id => how many x-axis labels it has
	if (($xlabels['plot_placeholder'] ?? 0) < 1) { $bad[] = "on $window: #plot_placeholder has no x-axis labels"; }
}
qual("On answer.php, replot the intervals plot with every number 70,000,000,000,000 (as when both players' intervals are exactly the answer, here a huge one), on phones 320 and 390 pixels wide and in windows 720 and 1280 pixels wide",
	'The plot keeps an x-axis label', !$bad, listing($bad));
qual('As Dana, answer a question in a window 230 pixels wide (as a 690-pixel window zoomed to 300% is, narrower than WCAG\'s 320 pixels)',
	'The answer is revealed, with the Next button, and both plots drawn as wide as their divs, with no JavaScript errors',
	$small['animating'] === 0 && $small['info'] === 'visible' && !$small['errors'] && count($small['drawn']) == 2
	&& !array_filter($small['drawn'], fn($p) => !preg_match('/: (\d+) of \1$/', $p)), json_encode($small));
qual('Narrow the laptop\'s summary.php to 230 pixels (as above)', 'Its 11 plots are drawn as wide as their divs',
	count($small_summary) == 11 && !array_filter($small_summary, fn($p) => !preg_match('/: (\d+) of \1$/', $p)), json_encode($small_summary));

qual('As Dana, on question.php, type 1 as the lower bound and 2 as the upper bound, then click Submit, on a phone and on a laptop',
	'answer.php shows the interval 1 to 2', $typed === array('a phone' => array(1, 2), 'a laptop' => array(1, 2)), json_encode($typed));

$margins = array_map(fn($d) => implode('; ', array_map(fn($m) => vsprintf('%.0f pixels left of it, %.0f right', $m), $d['popups'])),
	$looks['index.php?qout=1']);
$ok = !array_filter($looks['index.php?qout=1'], fn($d) => count($d['popups']) != 1 || abs($d['popups'][0][0] - $d['popups'][0][1]) > 2);
qual('Look at index.php?qout=1 on a phone and on a laptop',
	"The popup saying you've answered every question is centered side to side, give or take 2 pixels", $ok,
	"on a phone: {$margins['a phone']}\n    on a laptop: {$margins['a laptop']}");


#### How pages compare with the 2010 site's, in windows at least as wide as it was

$wide = array();  # page => window => description, in windows at least as wide as the 2010 site's layout (790 pixels)
foreach ($looks as $page => $by_device) {
	$wide[$page] = array('a window 790 pixels wide' => $at_790[$page], 'a laptop (1280 pixels wide)' => $by_device['a laptop']);
}
$what = "Look at each page ($pages) in a window 790 pixels wide (the 2010 site's width) and on a laptop";
$bad = array();
foreach ($wide as $page => $by_window) {
	foreach ($by_window as $window => $d) {
		foreach ($d['texts'] as $t) {
			if ($t['size'] < $t['oldSize']) { $bad[] = "$page in $window: \"$t[text]\" is $t[size]px, not $t[oldSize]px"; }
		}
	}
}
qual($what, 'No text is smaller than on the 2010 site', !$bad, listing($bad));
$bad = array();
foreach ($wide as $page => $by_window) {
	foreach ($by_window as $window => $d) {
		foreach ($d['texts'] as $t) {
			if (round($t['contrast'], 2) < $t['oldContrast']) {
				$bad[] = sprintf('%s in %s: "%s" has contrast %.2f:1, not %.2f:1', $page, $window, $t['text'], $t['contrast'], $t['oldContrast']);
			}
		}
	}
}
qual($what, "No text contrasts less with what's behind it than on the 2010 site", !$bad, listing($bad));
$bad = array();
foreach ($wide as $page => $by_window) {
	foreach ($by_window as $window => $d) {
		foreach ($d['outlines'] as list($which, $contrast)) {
			if (round($contrast, 2) < 8.27) { $bad[] = sprintf('%s in %s: %s, %.2f:1', $page, $window, $which, $contrast); }
		}
	}
}
qual($what, "The borders of the text fields and of the sidebar's boxes contrast with what's inside and outside them at least as the 2010 site's did (black, against the light blue #8CA3D1 around them, 8.27:1)",
	!$bad, listing($bad));
$bad = array();
foreach ($looks as $page => $by_device) {
	foreach ($by_device + array('a window 790 pixels wide' => $at_790[$page]) as $device => $d) {
		foreach ($d['texts'] as $t) { if ($t['transform'] !== 'none') { $bad[] = "$page on $device: \"$t[text]\" is $t[transform]"; } }
	}
}
qual("Look at each page ($pages) on a phone, on a laptop, and in a window 790 pixels wide, and at answer.php and summary.php on a laptop narrowed to 320 pixels",
	'Each text is in the case it was written in, as on the 2010 site (not transformed, as to all caps)', !$bad, listing($bad));
$bad = array();
foreach (array('answer.php', 'summary.php') as $page) {
	foreach ($wide[$page] as $window => $d) {
		foreach (array_column($d['plots'], 'width', 'id') as $id => $w) {
			$least = preg_match('/^calplot/', $id) ? 125 : (preg_match('/^summary_plot_q/', $id) ? 262 : 550);  # the 2010 site's width for it
			if ($w < $least) { $bad[] = "$page in $window: #$id is $w pixels wide, not $least"; }
		}
		$rows = count(array_unique(array_column($d['summaryPlots'], 0)));
		if ($rows > ceil(count($d['summaryPlots']) / 2)) { $bad[] = "$page in $window: its " . count($d['summaryPlots']) . " questions' plots take $rows rows"; }
	}
}
foreach ($at_790 as $page => $d) {
	if ($d['contentWidth'] > 790) { $bad[] = "$page in a window 790 pixels wide: its content is $d[contentWidth] wide"; }
}
qual("Look at answer.php and summary.php in a window 790 pixels wide and on a laptop, and at each page ($pages) in the 790-pixel window",
	"The plots are at least as big as on the 2010 site: answer.php's 2 and summary.php's scores at least 550 pixels wide, and summary.php's questions' at least 262, 2 to a row; and nothing sticks out sideways",
	!$bad, listing($bad));
$bad = array();
foreach (array('the home page', 'highscores.php') as $page) {
	foreach ($wide[$page] as $window => $d) {
		foreach ($d['rows'] as $tops) {
			foreach (array_slice($tops, 1) as $i => $top) {
				if ($top - $tops[$i] > 20) { $bad[] = sprintf('%s in %s: rows %d and %d are %.1f pixels apart', $page, $window, $i + 1, $i + 2, $top - $tops[$i]); }
			}
		}
	}
}
qual('Look at the home page and highscores.php in a window 790 pixels wide and on a laptop',
	"The high score lists' rows are at most 20 pixels apart, as on the 2010 site", !$bad, listing($bad));
$bad = array();
foreach ($wide as $page => $by_window) {
	foreach ($by_window as $window => $d) {
		list(list($top, $right, $bottom), list($text_top, $text_right, $text_bottom)) = $d['tagline'];
		$gaps = array('above' => $text_top - $top, 'below' => $bottom - $text_bottom, 'right of' => $right - $text_right);  # where in the band => the room there
		if (abs($gaps['above'] - $gaps['below']) > 2 || $gaps['right of'] < max($gaps['above'], $gaps['below'])) {
			$bad[] = "$page in $window: " . implode(', ', array_map(fn($where, $room) => sprintf('%.1f pixels %s it', $room, $where), array_keys($gaps), $gaps));
		}
	}
}
qual($what, 'The tagline ("know what you know") is centered top to bottom in its band (band 2), give or take a pixel, and at least as far from the band\'s right end as from its top and bottom',
	!$bad, listing($bad));

# The links to question.php (which starts the clock on a new question as soon as it loads,
# so must load only when a player asks for a question, not when a browser prefetches a link
# or shows a link's preview) on answer.php and summary.php, in the 790-pixel window
$links = "[...document.querySelectorAll('a[href]')].map(a => a.href).filter(h => new URL(h).pathname.endsWith('/question.php'))";
$question_links = array('answer.php' => $chromium->run($tabs_790['answer.php'], $links), 'summary.php' => $chromium->run($tabs_790['summary.php'], $links));
qual('Look at answer.php and summary.php in a window 790 pixels wide',
	"Neither links to question.php (as the 2010 site didn't), which starts a question's clock as soon as it loads, as browsers may do for a link by prefetching it or showing its preview",
	!array_filter($question_links), json_encode($question_links));
$chromium->load($tabs_790['answer.php'], "document.querySelector('#revealed_info .mybutton').click()");
$next = $chromium->run($tabs_790['answer.php'], 'location.href');
$chromium->run($tabs_790['answer.php'], "location.href = 'about:blank'");  # so its question's clock, on running out, submits nothing
qual('On answer.php, in a window 790 pixels wide, click Next', 'question.php loads', $next === "$base_url/question.php", "the browser shows $next");

# In browsers too old to have ResizeObserver (from before about 2020), in a window 790
# pixels wide, as Dana, answer a question, and, as Alice, look at her session's summary,
# noting any JavaScript errors; 3 seconds after each page loads, see whether answer.php's
# info (with the Next button) shows, and how wide each plot is drawn (if at all), of how wide its div is
$old_browser = 'delete window.ResizeObserver; window.errors = []; addEventListener("error", e => errors.push(e.message));';
$tab = $chromium->tab(790, FALSE, $dana_b->cookies);
$chromium->send('Page.addScriptToEvaluateOnNewDocument', array('source' => $old_browser), $tab);
$chromium->load($tab, 'location.href = ' . json_encode("$base_url/question.php"));
$chromium->run($tab, 'lower_bound.focus()');
$chromium->type($tab, '1');
$chromium->run($tab, 'upper_bound.focus()');
$chromium->type($tab, '2');
$chromium->load($tab, "document.querySelector('#answer_form .mybutton').click()");
$old_answer = $chromium->run($tab, "new Promise(r => setTimeout(r, 3000)).then(() => ({info: getComputedStyle(revealed_info).visibility, errors, drawn: $drawn}))");
$tab = $chromium->tab(790, FALSE, $alice_b->cookies);
$chromium->send('Page.addScriptToEvaluateOnNewDocument', array('source' => $old_browser), $tab);
$chromium->load($tab, 'location.href = ' . json_encode("$base_url/{$urls['summary.php']}"));
$old_summary = $chromium->run($tab, "new Promise(r => setTimeout(r, 3000)).then(() => ({errors, drawn: $drawn}))");
$full = fn($drawn) => !array_filter($drawn, fn($p) => !preg_match('/: (\d+) of \1$/', $p));  # whether each plot is drawn as wide as its div
qual('In a browser without ResizeObserver (as browsers from before about 2020 are), in a window 790 pixels wide, as Dana, answer a question',
	'The answer is revealed, with the Next button, and both plots drawn as wide as their divs, with no JavaScript errors',
	$old_answer['info'] === 'visible' && !$old_answer['errors'] && count($old_answer['drawn']) == 2 && $full($old_answer['drawn']), json_encode($old_answer));
qual('In a browser without ResizeObserver (as above), in a window 790 pixels wide, as Alice, look at the summary of her finished session',
	'Its 11 plots are drawn as wide as their divs, with no JavaScript errors',
	!$old_summary['errors'] && count($old_summary['drawn']) == 11 && $full($old_summary['drawn']), json_encode($old_summary));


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
