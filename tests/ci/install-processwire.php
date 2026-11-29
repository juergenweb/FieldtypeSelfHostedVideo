<?php
/**
 * Installs ProcessWire on the command line for the tests in GitHub Actions (the installer of ProcessWire needs a browser).
 * It does what the installer does with the profile "site-blank": the tables, the files of the profile, site/config.php and
 * the superuser. Then it installs this module.
 *
 *   php tests/ci/install-processwire.php <folder of ProcessWire> <folder of the module>
 *
 * The database comes from the environment: DB_HOST, DB_PORT, DB_NAME, DB_USER, DB_PASS.
 */
if(PHP_SAPI !== 'cli') exit("Run this from the command line.\n");
if($argc < 3) exit("Usage: php install-processwire.php <folder of ProcessWire> <folder of the module>\n");

$root = rtrim(realpath($argv[1]), '/\\');
$module = rtrim(realpath($argv[2]), '/\\');
if(!$root || !is_file("$root/index.php") || !is_dir("$root/site-blank")) exit("Not a ProcessWire folder: $argv[1]\n");
if(!$module || !is_file("$module/FieldtypeSelfHostedVideo.module.php")) exit("Not the module folder: $argv[2]\n");

$db = array(
	'host' => getenv('DB_HOST') ?: '127.0.0.1',
	'port' => (int) (getenv('DB_PORT') ?: 3306),
	'name' => getenv('DB_NAME') ?: 'pwtest',
	'user' => getenv('DB_USER') ?: 'root',
	'pass' => (string) getenv('DB_PASS'),
);

function copyTree($from, $to, array $skip = array()) {
	if(!is_dir($to)) mkdir($to, 0755, true);
	foreach(scandir($from) as $name) {
		if($name === '.' || $name === '..' || in_array($name, $skip, true)) continue;
		if(is_dir("$from/$name")) copyTree("$from/$name", "$to/$name", $skip);
		else copy("$from/$name", "$to/$name");
	}
}

// 1. the site folder of the profile
if(is_dir("$root/site")) exit("There is a site folder already: $root/site\n");
copyTree("$root/site-blank", "$root/site");
foreach(array('assets/cache', 'assets/logs', 'assets/sessions', 'assets/files') as $dir) {
	if(!is_dir("$root/site/$dir")) mkdir("$root/site/$dir", 0777, true);
}
if(is_dir("$root/site/install/files")) copyTree("$root/site/install/files", "$root/site/assets/files");

// 2. the tables
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$mysqli = new mysqli($db['host'], $db['user'], $db['pass'], '', $db['port']);
$mysqli->set_charset('utf8mb4');
$mysqli->query('DROP DATABASE IF EXISTS `' . $db['name'] . '`');
$mysqli->query('CREATE DATABASE `' . $db['name'] . '` CHARACTER SET utf8mb4');
$mysqli->select_db($db['name']);
// (the dump has comment lines that start with "--" and no space, which MySQL does not take as a comment)
$sql = preg_replace('/^--.*$/m', '', file_get_contents("$root/site/install/install.sql"));
if($mysqli->multi_query($sql)) {
	do { if($result = $mysqli->store_result()) $result->free(); } while($mysqli->more_results() && $mysqli->next_result());
}
$mysqli->close();

// 3. site/config.php
$salt = bin2hex(random_bytes(20));
$config = file_get_contents("$root/site/config.php");
$config .= "\n\$config->dbHost = " . var_export($db['host'], true) . ";"
	. "\n\$config->dbPort = " . var_export((string) $db['port'], true) . ";"
	. "\n\$config->dbName = " . var_export($db['name'], true) . ";"
	. "\n\$config->dbUser = " . var_export($db['user'], true) . ";"
	. "\n\$config->dbPass = " . var_export($db['pass'], true) . ";"
	. "\n\$config->dbCharset = 'utf8mb4';"
	. "\n\$config->userAuthSalt = '$salt';"
	. "\n\$config->tableSalt = '" . bin2hex(random_bytes(20)) . "';"
	. "\n\$config->chmodDir = '0755';"
	. "\n\$config->chmodFile = '0644';"
	. "\n\$config->timezone = 'Europe/Vienna';"
	. "\n\$config->defaultAdminTheme = 'AdminThemeUikit';"
	. "\n\$config->installed = " . time() . ";"
	. "\n\$config->sessionName = 'pwtest';"
	. "\n\$config->debug = false;"
	. "\n\$config->httpHosts = array('localhost');\n";
file_put_contents("$root/site/config.php", $config);

// 4. the module, as the module folder of a site has it
copyTree($module, "$root/site/modules/FieldtypeSelfHostedVideo", array('.git', 'vendor', 'node_modules', '.phpunit.cache'));

// the unit tests save pages of a template "shvtest", and a guest may only view a page whose template has a file; the tests
// that ask the website over HTTP replace this file by their own (and remove it)
file_put_contents("$root/site/templates/shvtest.php", '<?php namespace ProcessWire; /* shvtest-marker: made by the tests of FieldtypeSelfHostedVideo, removed by them */ ?>');

// 5. start ProcessWire, make the superuser, install the module
$_SERVER['HTTP_HOST'] = 'localhost';
chdir($root);
require "$root/index.php";
$wire = \ProcessWire\wire();
$user = $wire->users->get($wire->config->superUserPageID);
if(!$user->id) { $user = new \ProcessWire\User(); $user->id = $wire->config->superUserPageID; }
$user->of(false);
$user->name = 'admin';
$user->pass = bin2hex(random_bytes(12));
$user->email = 'admin@example.com';
if(!$user->roles->has('superuser')) $user->roles->add($wire->roles->get('name=superuser'));
$wire->users->save($user);
// the permission page-view of the guest is only in memory after the install: save it, or guests cannot view child pages
foreach(array('guest') as $roleName) { $role = $wire->roles->get($roleName); $role->addPermission('page-view'); $role->save(); }
$wire->modules->refresh();
$wire->modules->install('FieldtypeSelfHostedVideo');
if(!$wire->modules->isInstalled('FieldtypeSelfHostedVideo')) exit("The module could not be installed.\n");
foreach(array('InputfieldSelfHostedVideo', 'TextformatterSelfHostedVideo', 'ProcessSelfHostedVideos') as $name) {
	if(!$wire->modules->isInstalled($name)) $wire->modules->install($name);
}
echo 'ProcessWire ' . $wire->config->version . ' and the module are installed in ' . $root . "\n";
