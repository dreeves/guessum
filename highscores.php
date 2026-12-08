<?php

require_once('guessum_lib.php');

# every finished session, highest score first
$leaders = get_leaders();

?>
<!DOCTYPE html PUBLIC "-//W3C//DTD XHTML 1.0 Strict//EN" "http://www.w3.org/TR/xhtml1/DTD/xhtml1-strict.dtd">
<html xmlns="http://www.w3.org/1999/xhtml">
<head>
	<link rel="stylesheet" type="text/css" href="css/guessum.css" />
	<title>Guessum</title>
</head>
<body>

<div id="content">

<div id="logo" onclick="window.location='index.php';">Guess<span style="color: rgb(140, 163, 209)">um</span></div>
<div id="band1"></div>
<div id="band2">know what you know</div>

<strong>All-Time High Scorers</strong>
<table style="margin: 0px auto;">
	<?php foreach ($leaders as $i => $leader) { ?>
		<tr>
			<td width="125px" align="left"><?php print($i+1 . ". " . htmlspecialchars($leader['name'])); ?></td>
			<td width="75px" align="right"><?php print($leader['score']); ?></td>
			<td width="100px" align="right"><?php print($leader['date']); ?></td>
		</tr>
	<?php } ?>
</table>

</div>

</body>
</html>
