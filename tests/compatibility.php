<?php
// Execute the actual patched OpenCart controller/model in the target PHP runtime.
error_reporting(E_ALL);
set_error_handler(function ($severity, $message, $file, $line) {
    throw new ErrorException($message, 0, $severity, $file, $line);
});

function check($condition, $message) {
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

check(isset($argv[1], $argv[2]), 'Usage: php tests/compatibility.php <upload-dir> <patched-dir>');
$source = rtrim($argv[1], '/');
$target = rtrim($argv[2], '/');
$xml = new DOMDocument();
check($xml->load(dirname(__DIR__) . '/install.xml', LIBXML_NONET), 'Invalid OCMOD XML');

$expectedCounts = array(1, 8, 1, 1, 2, 1, 1);
$operationIndex = 0;
foreach ($xml->getElementsByTagName('file') as $file) {
    $path = $file->getAttribute('path');
    $content = file_get_contents($source . '/' . $path);
    $lines = explode("\n", str_replace("\r\n", "\n", $content));
    foreach ($file->getElementsByTagName('operation') as $operation) {
        $search = trim($operation->getElementsByTagName('search')->item(0)->textContent);
        $add = $operation->getElementsByTagName('add')->item(0);
        $position = $add->getAttribute('position');
        $added = explode("\n", $add->textContent);
        $matched = 0;
        $output = array();
        foreach ($lines as $line) {
            if (stripos($line, $search) !== false) {
                ++$matched;
                if ($position === 'before') {
                    $output = array_merge($output, $added);
                }
                $output[] = $line;
                if ($position === 'after') {
                    $output = array_merge($output, $added);
                }
            } else {
                $output[] = $line;
            }
        }
        check(isset($expectedCounts[$operationIndex]) && $matched === $expectedCounts[$operationIndex],
            'Unexpected number of OCMOD matches: ' . $path . ': ' . $search . ' (' . $matched . ')');
        ++$operationIndex;
        $lines = $output;
    }
    $destination = $target . '/' . $path;
    if (!is_dir(dirname($destination))) {
        mkdir(dirname($destination), 0777, true);
    }
    file_put_contents($destination, implode("\n", $lines));
}
check($operationIndex === count($expectedCounts), 'Unexpected OCMOD operation count');
echo "OCMOD: all 7 operations / 15 anchor matches passed\n";

class Controller {
    public $request;
}
class Model {
    public $config;
    public $db;
}
class TestConfig {
    public function get($key) {
        check($key === 'config_language_id', 'Unexpected config key');
        return 1;
    }
}
class TestDb {
    public $pdo;
    public function __construct() {
        $this->pdo = new PDO('sqlite::memory:');
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->pdo->exec('CREATE TABLE oc_product (product_id INTEGER PRIMARY KEY, stock_status_id INTEGER, quantity INTEGER, status INTEGER, model TEXT, price REAL, sort_order INTEGER)');
        $this->pdo->exec('CREATE TABLE oc_product_description (product_id INTEGER, language_id INTEGER, name TEXT)');
        $this->pdo->exec("INSERT INTO oc_product VALUES (1,5,0,1,'M1',10,1),(2,5,12,1,'M2',20,2),(3,7,0,1,'M3',30,3),(4,5,1,0,'M4',40,4)");
        $this->pdo->exec("INSERT INTO oc_product_description VALUES (1,1,'Alpha'),(2,1,'Beta'),(3,1,'Gamma'),(4,1,'Delta'),(1,2,'Alpha translated')");
    }
    public function query($sql) {
        $rows = $this->pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC);
        return (object) array('rows' => $rows, 'row' => isset($rows[0]) ? $rows[0] : array());
    }
    public function escape($value) {
        return str_replace("'", "''", $value);
    }
}

define('DB_PREFIX', 'oc_');
require $target . '/admin/controller/catalog/product.php';
require $target . '/admin/model/catalog/product.php';

$controller = new ControllerCatalogProduct();
$controller->request = (object) array('get' => array());
$parse = new ReflectionMethod($controller, 'probgGetStockStatusFilter');
// Reflection methods are invokable by default since PHP 8.1;
// setAccessible() is deprecated in PHP 8.5.
if (PHP_VERSION_ID < 80100) {
    $parse->setAccessible(true);
}
$values = array(
    array(null, ''), array('', ''), array('0', ''), array('-1', ''),
    array('1', 1), array('7', 7), array('2147483647', 2147483647),
    array('2147483648', ''), array('1.5', ''), array('1 OR 1=1', ''),
    array(array('5'), ''), array('garbage', '')
);
foreach ($values as $test) {
    $controller->request->get = $test[0] === null ? array() : array('filter_stock_status_id' => $test[0]);
    check($parse->invoke($controller) === $test[1], 'Unexpected normalized filter for ' . json_encode($test[0]));
}
echo "Controller: input validation passed (" . count($values) . " cases)\n";

$controllerSource = file_get_contents($target . '/admin/controller/catalog/product.php');
check(substr_count($controllerSource, "\$url .= '&filter_stock_status_id='") === 8, 'URL propagation incomplete');
$filterPosition = strpos($controllerSource, "\$filter_data['filter_stock_status_id'] = \$this->probgGetStockStatusFilter();");
$totalPosition = strpos($controllerSource, 'getTotalProducts($filter_data)');
check($filterPosition !== false && $totalPosition !== false && $filterPosition < $totalPosition, 'Filter must precede both queries');

$model = new ModelCatalogProduct();
$model->config = new TestConfig();
$model->db = new TestDb();

function ids($rows) {
    return array_map('intval', array_column($rows, 'product_id'));
}
$cases = array(
    array(array(), array(1,2,4,3), 4),
    array(array('filter_stock_status_id' => ''), array(1,2,4,3), 4),
    array(array('filter_stock_status_id' => 5), array(1,2,4), 3),
    array(array('filter_stock_status_id' => 7), array(3), 1),
    array(array('filter_stock_status_id' => 999), array(), 0),
    array(array('filter_stock_status_id' => 5, 'filter_quantity' => '0'), array(1), 1),
    array(array('filter_stock_status_id' => 5, 'filter_status' => '0'), array(4), 1),
    array(array('filter_stock_status_id' => 5, 'filter_status' => '1'), array(1,2), 2),
    array(array('filter_stock_status_id' => 5, 'filter_name' => 'Be'), array(2), 1),
    array(array('filter_stock_status_id' => 5, 'sort' => 'p.quantity', 'order' => 'DESC'), array(2,4,1), 3),
    array(array('filter_stock_status_id' => 5, 'start' => 1, 'limit' => 1), array(2), 3)
);
foreach ($cases as $case) {
    check(ids($model->getProducts($case[0])) === $case[1], 'Unexpected product list: ' . json_encode($case[0]));
    check((int)$model->getTotalProducts($case[0]) === $case[2], 'Unexpected total: ' . json_encode($case[0]));
}
echo "Model: product rows and filtered totals passed (" . count($cases) . " cases)\n";
