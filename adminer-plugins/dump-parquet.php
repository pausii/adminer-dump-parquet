<?php

use codename\parquet\data\{DataColumn, DataField, DataType, DecimalDataField, Schema};
use codename\parquet\ParquetWriter;

/** Export to Apache Parquet (.parquet); multi-table export is a ZIP of one file per table
* @uses vendor/codename/parquet, ZipArchive, ext-gmp, ext-bcmath, ext-zlib
*/
class AdminerDumpParquet extends Adminer\Plugin {
	private $files = array();
	private $temporary = array();
	private $archive = false;
	private $registered = false;
	private $memoryLimit;

	function __construct() {
		$limit = trim(ini_get('memory_limit'));
		$units = array('k' => 1024, 'm' => 1048576, 'g' => 1073741824);
		$this->memoryLimit = (float) $limit * ($units[strtolower(substr($limit, -1))] ?? 1);
	}

	private function available() {
		$loader = __DIR__ . '/../vendor/autoload.php';
		if (!extension_loaded('gmp') || !extension_loaded('bcmath') || !extension_loaded('zlib')
			|| !class_exists('ZipArchive') || !is_readable($loader)) {
			return false;
		}
		require_once $loader;
		return class_exists(ParquetWriter::class) && class_exists(DecimalDataField::class);
	}

	function dumpFormat() {
		return $this->available() ? array('parquet' => 'Parquet') : array();
	}

	private function active() {
		return ($_POST['format'] ?? '') === 'parquet';
	}

	function dumpTable($table, $style, $is_view = 0) {
		if ($this->active()) {
			return true;
		}
	}

	function dumpHeaders($identifier, $multi_table = false) {
		if (!$this->active()) {
			return;
		}
		$_POST['output'] = 'file';
		$this->archive = (bool) $multi_table;
		header('Cache-Control: private, no-store');
		header('Content-Type: ' . ($this->archive ? 'application/zip' : 'application/vnd.apache.parquet'));
		return $this->archive ? 'zip' : 'parquet';
	}

	private function temporaryFile() {
		if (!$this->registered) {
			register_shutdown_function(function () { $this->cleanup(); });
			$this->registered = true;
		}
		$path = tempnam(sys_get_temp_dir(), 'pqt');
		if ($path === false) {
			throw new RuntimeException('Temporary storage unavailable');
		}
		$this->temporary[$path] = true;
		return $path;
	}

	private function cleanup() {
		$this->files = array();
		foreach ($this->temporary as $path => $_) {
			if (!is_file($path) || @unlink($path)) {
				unset($this->temporary[$path]);
			}
		}
	}

	// Never include SQL, row values, filesystem paths or exception messages in the response.
	private function abortExport($stage) {
		$this->cleanup();
		$this->reportFailure($stage);
	}

	protected function reportFailure($stage) {
		error_log('Adminer Parquet export failed: ' . $stage);
		if (!headers_sent()) {
			http_response_code(500);
			header_remove('Content-Disposition');
			header('Content-Type: text/plain; charset=UTF-8');
		}
		exit("Parquet export failed ($stage). Discard this download.");
	}

	// Convert I/O warnings (including library writes) into an aborted export.
	private function guardIO() {
		set_error_handler(static function ($severity, $message) {
			if (error_reporting() & $severity) {
				throw new RuntimeException('Export I/O failure');
			}
			return false;
		}, E_WARNING | E_USER_WARNING);
	}

	function dumpData($table, $style, $query, $select = array(), $where = array(), $group = array(), $order = array()) {
		if (!$this->active()) {
			return;
		}
		$stage = 'dependencies';
		$this->guardIO();
		try {
			if (!$this->available()) {
				throw new RuntimeException();
			}
			$stage = 'query';
			// Fetch metadata before opening an unbuffered result on the same connection.
			$fields = (string) $table !== '' ? Adminer\fields($table) : array();
			$result = $query != ''
				? Adminer\connection()->query($query, 1)
				: Adminer\driver()->select($table, $select ?: array('*'), $where, $group, $order, 0);
			if (!is_object($result)) {
				throw new RuntimeException();
			}
			$stage = 'writing table';
			$file = $this->temporaryFile();
			$handle = fopen($file, 'w+b');
			if (!$handle) {
				throw new RuntimeException();
			}
			try {
				$this->writeResult($handle, $result, $fields, $select);
				if (!fflush($handle) || fseek($handle, -4, SEEK_END) !== 0 || fread($handle, 4) !== 'PAR1') {
					throw new RuntimeException();
				}
			} finally {
				fclose($handle);
			}
			$this->files[$this->fileName($table)] = $file;
		} catch (Throwable $e) {
			$this->abortExport($stage);
		} finally {
			restore_error_handler();
		}
		return true;
	}

	private function writeResult($handle, $result, $fields, $select) {
		$metadata = array();
		if (method_exists($result, 'fetch_fields')) {
			$metadata = $result->fetch_fields();
			// Raw MySQL queries have no table schema. Distinguish BLOBs from TEXT.
			if ($result instanceof mysqli_result) {
				foreach ($metadata as $column) {
					if (!isset($fields[$column->name]) && $column->charsetnr === 63
						&& in_array($column->type, array(MYSQLI_TYPE_BLOB, MYSQLI_TYPE_TINY_BLOB,
							MYSQLI_TYPE_MEDIUM_BLOB, MYSQLI_TYPE_LONG_BLOB, MYSQLI_TYPE_STRING,
							MYSQLI_TYPE_VAR_STRING), true)) {
						$fields[$column->name] = array('type' => 'blob');
					}
				}
			}
		} elseif ($result instanceof PDOStatement) {
			for ($i = 0; $i < $result->columnCount(); $i++) {
				$metadata[] = (object) $result->getColumnMeta($i);
			}
		}
		$row = $result->fetch_assoc();
		$names = $metadata ? array_column($metadata, 'name') : ($row ? array_keys($row) : array());
		if (!$names && (!$select || $select === array('*'))) {
			$names = array_keys($fields);
		}
		if (!$names) {
			throw new RuntimeException('No result schema');
		}

		$schema = $types = array();
		$counts = array_count_values($names);
		$projection = implode(', ', $select);
		foreach ($counts as $name => $count) {
			$field = $fields[$name] ?? array();
			$type = strtolower($field['type'] ?? '');
			// Adminer adds HEX(col) and BIN(col + 0) aliases after the original columns.
			$converted = false;
			if (in_array($type, array('binary', 'varbinary', 'bit'), true) && function_exists('Adminer\convert_field')) {
				$expr = Adminer\convert_field($field);
				$converted = $expr && strpos($projection, $expr . ' AS ' . Adminer\idf_escape($name)) !== false;
			}
			if ($count > ($converted ? 2 : 1)) {
				throw new RuntimeException('Duplicate column');
			}
			$types[$name] = $this->columnType($field, $converted);
			$schema[$name] = $this->dataField((string) $name, $types[$name], $field);
		}
		$writer = new ParquetWriter(new Schema(array_values($schema)), $handle);
		$columns = array();
		$rows = $bytes = 0;
		while (is_array($row)) {
			foreach ($types as $name => $type) {
				$value = $row[$name];
				// Binary arrays expand into individual PHP integers in this library.
				$factor = $type === 'binary' ? 32 : ($type === 'hex' ? 16 : 1);
				$bytes += strlen((string) $value) * $factor + 32;
				if ($bytes >= 1048576 && $this->memoryLimit > 0
					&& memory_get_usage(true) + 4 * $bytes > $this->memoryLimit) {
					throw new RuntimeException('Insufficient memory for this row');
				}
				if ($type === 'decimal' && $value !== null && $schema[$name] instanceof DecimalDataField) {
					$this->validateDecimal((string) $value, $schema[$name]);
				}
				$columns[$name][] = $this->castValue($value, $type);
			}
			if (++$rows >= 1000 || $bytes >= 1048576) {
				$this->writeGroup($writer, $schema, $columns, $bytes);
				$columns = array();
				$rows = $bytes = 0;
			}
			$row = $result->fetch_assoc();
		}
		if (($result instanceof mysqli_result && ($row === false || Adminer\connection()->errno))
			|| ($result instanceof PDOStatement && $result->errorCode() !== '00000')) {
			throw new RuntimeException('Read error');
		}
		if ($rows) {
			$this->writeGroup($writer, $schema, $columns, $bytes);
		}
		$writer->finish();
	}

	private function writeGroup($writer, $schema, $columns, $bytes) {
		$this->checkSpace($bytes);
		$group = $writer->CreateRowGroup();
		foreach ($schema as $name => $field) {
			$group->WriteColumn(new DataColumn($field, $columns[$name]));
		}
		$group->finish();
	}

	private function checkSpace($estimate) {
		$free = @disk_free_space(sys_get_temp_dir());
		if ($free !== false && $free < $estimate + 1048576) {
			throw new RuntimeException('Insufficient temporary storage');
		}
	}

	private function validateDecimal($value, $field) {
		if (!preg_match('/^[+-]?(\d+)(?:\.(\d+))?$/D', $value, $parts)
			|| strlen(ltrim($parts[1], '0')) > $field->precision - $field->scale
			|| strlen($parts[2] ?? '') > $field->scale) {
			throw new RuntimeException('Value does not fit decimal schema');
		}
	}

	private function columnType($field, $converted) {
		$type = strtolower($field['type'] ?? '');
		switch ($type) {
			case 'bit':
				return $converted ? 'bits' : 'string';
			case 'bool': case 'boolean':
				return 'boolean';
			case 'bigint':
				if (!empty($field['unsigned']) || stripos($field['full_type'] ?? '', 'unsigned') !== false) {
					return 'string';
				}
				// fall through
			case 'tinyint': case 'smallint': case 'mediumint': case 'int': case 'integer': case 'year':
				return PHP_INT_SIZE >= 8 ? 'long' : 'string';
			case 'decimal': case 'numeric':
				return 'decimal';
			case 'float': case 'double': case 'real':
				return 'double';
			case 'binary': case 'varbinary': case 'tinyblob': case 'blob': case 'mediumblob': case 'longblob':
				return $converted ? 'hex' : 'binary';
			default:
				return 'string';
		}
	}

	private function dataField($name, $type, $field) {
		if ($type === 'binary' || $type === 'hex') {
			return new DataField($name, DataType::ByteArray);
		}
		if ($type === 'decimal') {
			// Use the library's integer-backed decimals only. Other scales remain exact text.
			if (preg_match('/\((\d+),\s*(\d+)\)/', $field['full_type'] ?? '', $m)
				&& $m[2] > 0 && $m[2] <= $m[1] && $m[1] <= (PHP_INT_SIZE >= 8 ? 18 : 9)) {
				return DecimalDataField::create($name, (int) $m[1], (int) $m[2]);
			}
			$type = 'string';
		}
		return DataField::createFromType($name, $type === 'bits' ? 'string' : $type);
	}

	private function castValue($value, $type) {
		if ($value === null) {
			return null;
		}
		switch ($type) {
			case 'boolean':
				if (in_array($value, array(true, 1, '1', 't', 'true'), true)) {
					return true;
				}
				if (in_array($value, array(false, 0, '0', 'f', 'false'), true)) {
					return false;
				}
				throw new RuntimeException('Invalid boolean');
			case 'long':
				$integer = (int) $value;
				if ((string) $integer !== (string) $value) {
					throw new RuntimeException('Invalid integer');
				}
				return $integer;
			case 'double':
				if (!is_numeric($value) || !is_finite((float) $value)) {
					throw new RuntimeException('Invalid number');
				}
				return (float) $value;
			case 'hex':
				$value = hex2bin($value);
				if ($value === false) {
					throw new RuntimeException('Invalid hexadecimal data');
				}
				// fall through
			case 'binary':
				return unpack('C*', $value);
			default:
				if (!preg_match('//u', (string) $value)) {
					throw new RuntimeException('Invalid UTF-8');
				}
				return (string) $value;
		}
	}

	private function createArchive() {
		$this->checkSpace(array_sum(array_map('filesize', $this->files)));
		$file = $this->temporaryFile();
		$zip = new ZipArchive;
		if ($zip->open($file, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
			throw new RuntimeException('Cannot create archive');
		}
		foreach ($this->files as $name => $path) {
			if (!$zip->addFile($path, $name)) {
				throw new RuntimeException('Cannot add entry');
			}
		}
		if (!$zip->close()) {
			throw new RuntimeException('Cannot finish archive');
		}
		return $file;
	}

	function dumpFooter() {
		if (!$this->active()) {
			return;
		}
		$this->guardIO();
		try {
			if (!$this->files || (!$this->archive && count($this->files) !== 1)) {
				throw new RuntimeException('Unexpected file count');
			}
			$file = $this->archive ? $this->createArchive() : reset($this->files);
			$size = filesize($file);
			if (!$size || readfile($file) !== $size) {
				throw new RuntimeException('Incomplete download');
			}
		} catch (Throwable $e) {
			$this->abortExport('download');
		} finally {
			restore_error_handler();
			$this->cleanup();
		}
		return true;
	}

	protected function fileName($table) {
		$base = preg_replace('~[^\w.-]+~', '_', (string) $table) ?: "query";
		$name = "$base.parquet";
		$i = 2;
		while (isset($this->files[$name])) {
			$name = $base . "_$i.parquet";
			$i++;
		}
		return $name;
	}

	protected $translations = array(
		'id' => array('' => 'Export ke Apache Parquet (.parquet); multi-tabel jadi ZIP'),
	);
}
