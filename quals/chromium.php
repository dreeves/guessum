<?php

# Headless Chromium, so quals can look at pages as a browser lays them out. It's driven
# via the Chrome DevTools Protocol (CDP), over a pipe: with --remote-debugging-pipe,
# Chromium reads commands from its file descriptor 3 and writes their results, and events,
# to its file descriptor 4, as JSON messages each ended by a NUL byte. The pipe reaches
# quals.php as a TCP connection, via compose.yml's browser service.
class Chromium {
	private $pipe;  # the connection to Chromium's DevTools pipe
	private $id = 0;  # the id of the last command sent
	private $backlog = array();  # messages received while awaiting others

	# Start a Chromium, by connecting to compose.yml's browser service
	function __construct() {
		$this->pipe = stream_socket_client('tcp://127.0.0.1:9222', $errno, $error, 10);
		insist($this->pipe !== FALSE, "Could not connect to the browser service: $error");
		stream_set_timeout($this->pipe, 60);
	}

	# Wait for the first message from Chromium, counting ones already received, for which
	# $wanted is true, and return it
	private function await($wanted) {
		foreach ($this->backlog as $i => $msg) {
			if ($wanted($msg)) { unset($this->backlog[$i]); return $msg; }
		}
		while (!$wanted($msg = json_decode((string)stream_get_line($this->pipe, 1 << 26, "\0"), TRUE))) {
			insist($msg !== NULL, 'Chromium quit, or sent nothing for 60 seconds');
			$this->backlog[] = $msg;
		}
		return $msg;
	}

	# Send CDP command $method, with params $params, to the tab whose session id is $tab (or
	# to the browser, if NULL), and return its result
	function send($method, $params = array(), $tab = NULL) {
		$id = ++$this->id;
		fwrite($this->pipe, json_encode(array('id' => $id, 'method' => $method, 'params' => (object)$params)
			+ ($tab === NULL ? array() : array('sessionId' => $tab))) . "\0");
		$msg = $this->await(fn($m) => ($m['id'] ?? NULL) === $id);
		insist(!isset($msg['error']), "$method failed: " . json_encode($msg['error'] ?? NULL));
		return $msg['result'];
	}

	# Open a tab, in a browser context of its own (so it has its own cookies), with a window
	# sized as size sizes it, and with cookies $cookies (as name => value) for $base_url.
	# Return its session id.
	function tab($width, $phone, $cookies = array()) {
		global $base_url;
		$context = $this->send('Target.createBrowserContext')['browserContextId'];
		$target = $this->send('Target.createTarget', array('url' => 'about:blank', 'browserContextId' => $context))['targetId'];
		$tab = $this->send('Target.attachToTarget', array('targetId' => $target, 'flatten' => TRUE))['sessionId'];
		$this->size($tab, $width, $phone);
		$this->send('Page.enable', array(), $tab);
		$this->send('Page.setLifecycleEventsEnabled', array('enabled' => TRUE), $tab);
		foreach ($cookies as $name => $value) {
			$this->send('Network.setCookie', array('name' => $name, 'value' => $value, 'url' => $base_url), $tab);
		}
		return $tab;
	}

	# Make tab $tab's window $width pixels wide (and 800 tall), and a phone's, which honors
	# pages' viewport tags, if $phone
	function size($tab, $width, $phone) {
		$this->send('Emulation.setDeviceMetricsOverride',
			array('width' => $width, 'height' => 800, 'deviceScaleFactor' => 1, 'mobile' => $phone), $tab);
	}

	# In tab $tab, type $text, a key at a time, into whatever has the focus
	function type($tab, $text) {
		foreach (mb_str_split($text) as $key) {
			$this->send('Input.dispatchKeyEvent', array('type' => 'keyDown', 'key' => $key, 'text' => $key), $tab);
			$this->send('Input.dispatchKeyEvent', array('type' => 'keyUp', 'key' => $key), $tab);
		}
	}

	# The value of JavaScript expression $js (awaited, if it's a promise) in tab $tab
	function run($tab, $js) {
		$r = $this->send('Runtime.evaluate', array('expression' => $js, 'returnByValue' => TRUE, 'awaitPromise' => TRUE), $tab);
		insist(!isset($r['exceptionDetails']), 'JavaScript failed: ' . json_encode($r['exceptionDetails'] ?? NULL));
		return $r['result']['value'] ?? NULL;
	}

	# In tab $tab, run JavaScript $js, which loads a page (by setting location.href, say, or
	# submitting a form), and wait for that page to load
	function load($tab, $js) {
		$this->backlog = array_filter($this->backlog, fn($m) => ($m['sessionId'] ?? NULL) !== $tab);
		$this->run($tab, $js);
		$frame = $this->await(fn($m) => ($m['sessionId'] ?? NULL) === $tab && ($m['method'] ?? NULL) === 'Page.frameNavigated'
			&& !isset($m['params']['frame']['parentId']) && $m['params']['frame']['url'] !== 'about:blank')['params']['frame'];
		$this->await(fn($m) => ($m['sessionId'] ?? NULL) === $tab && ($m['method'] ?? NULL) === 'Page.lifecycleEvent'
			&& $m['params']['name'] === 'load' && $m['params']['loaderId'] === $frame['loaderId']);
	}
}

?>
