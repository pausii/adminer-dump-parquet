<?php
namespace Adminer;

if (PHP_SAPI !== 'cli') {
	exit;
}

class Plugin {}
require __DIR__ . '/../adminer-plugins/dump-parquet.php';

class Result extends \PDOStatement {
	protected function __construct() {}
	function fetch_assoc() { return $this->fetch(\PDO::FETCH_ASSOC); }
}
function connection() {
	static $db;
	if (!$db) {
		$db = new \PDO('sqlite::memory:');
		$db->setAttribute(\PDO::ATTR_STATEMENT_CLASS, array(Result::class));
		$db->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
	}
	return $db;
}
function fields($table) {
	return array(
		'id' => array('type'=>'bigint', 'full_type'=>'bigint unsigned'),
		'flag' => array('type'=>'tinyint', 'full_type'=>'tinyint(1)'),
		'amount' => array('type'=>'decimal', 'full_type'=>'decimal(40,19)'),
		'price' => array('type'=>'decimal', 'full_type'=>'decimal(12,2)'),
		'payload' => array('type'=>'blob'),
		'bits' => array('type'=>'bit', 'field'=>'bits'),
		'raw' => array('type'=>'varbinary', 'field'=>'raw'),
		'enabled' => array('type'=>'boolean'),
	);
}
function convert_field($field) {
	return $field['type'] === 'bit' ? 'BIN(bits + 0)' : 'HEX(raw)';
}
function idf_escape($name) { return $name; }
function driver() {
	return new class {
		function select($table, $select) {
			return connection()->query($GLOBALS['sql'][$table]);
		}
	};
}
class TestExport extends \AdminerDumpParquet {
	protected function reportFailure($stage) {
		throw new \RuntimeException($stage);
	}
}
function check($condition, $message) {
	if (!$condition) {
		throw new \RuntimeException($message);
	}
}
function render($multi, $tables) {
	$plugin = new TestExport;
	check($plugin->dumpFormat(), 'Missing dependencies');
	$plugin->dumpHeaders('test', $multi);
	foreach ($tables as $table) {
		$plugin->dumpData($table, 'data', '', array('*', 'HEX(raw) AS raw, BIN(bits + 0) AS bits'));
	}
	ob_start();
	$plugin->dumpFooter();
	return ob_get_clean();
}

$_POST['format'] = 'parquet';
$sql['sample'] = "SELECT '18446744073709551615' id, 2 flag, '0.1234567890123456789' amount,
	'-12345.67' price, X'00FF41' payload, '101' bits, '00FF' raw, 1 enabled
	UNION ALL SELECT NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL
	UNION ALL SELECT '0', -1, '0', '0.00', '', '0', '', 0";
$sql['empty'] = 'SELECT 1 AS flag WHERE 0';
$sql['many'] = 'WITH RECURSIVE t(n) AS (SELECT 1 UNION ALL SELECT n+1 FROM t WHERE n<10001) SELECT n AS flag FROM t';
$sql['invalid'] = 'SELECT missing FROM nonexistent';
$sql['duplicate'] = 'SELECT 1 AS flag, 2 AS flag';
$sql['badbool'] = 'SELECT 2 AS enabled';
$sql['badnumber'] = "SELECT '18446744073709551615' AS flag";
$sql['badhex'] = "SELECT 'GG' AS raw";
$sql['baddecimal'] = "SELECT '1.234' AS price";
$sql['largeblob'] = 'SELECT zeroblob(5000000) AS payload';

$dir = sys_get_temp_dir() . '/pqtest-' . bin2hex(random_bytes(8));
check(mkdir($dir, 0700), 'Test directory');
foreach (array('sample','empty','many') as $name) {
	$data = render(false, array($name));
	check(substr($data, 0, 4) === 'PAR1' && substr($data, -4) === 'PAR1', $name);
	check(file_put_contents("$dir/$name.parquet", $data) === strlen($data), 'Save');
}
foreach (array(array('sample'), array('sample','empty')) as $tables) {
	$data = render(true, $tables);
	file_put_contents("$dir/check.zip", $data);
	$zip = new \ZipArchive;
	check($zip->open("$dir/check.zip") === true && $zip->numFiles === count($tables), 'ZIP');
	foreach ($tables as $name) {
		check($zip->getFromName("$name.parquet") === file_get_contents("$dir/$name.parquet"), 'ZIP contents');
	}
	$zip->close();
}
foreach (array('invalid'=>'query','duplicate'=>'writing table','badbool'=>'writing table',
	'badnumber'=>'writing table','badhex'=>'writing table','baddecimal'=>'writing table') as $name => $expected) {
	try {
		render(true, array('sample', $name));
		throw new \RuntimeException('Expected error');
	} catch (\RuntimeException $e) {
		check($e->getMessage() === $expected, 'Wrong failure stage');
	}
}
$previousLimit = ini_set('memory_limit', '64M');
try {
	render(false, array('largeblob'));
	throw new \RuntimeException('Expected resource guard');
} catch (\RuntimeException $e) {
	check($e->getMessage() === 'writing table', 'Resource guard');
} finally {
	ini_set('memory_limit', $previousLimit);
}
$plugin = new TestExport;
$plugin->dumpHeaders('sql');
$plugin->dumpData('', 'table', "SELECT 1 AS test_column WHERE 0");
ob_start();
$plugin->dumpFooter();
file_put_contents("$dir/query.parquet", ob_get_clean());
echo $dir, PHP_EOL;
