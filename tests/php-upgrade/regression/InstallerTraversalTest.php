<?php
/**
 * Installer_Backoffice_ModuleController::checkpermissionsAction()/copyAction() built the path of the package to
 * check/copy as `getTmpDirectory(true) . "/" . base64_decode($file)`, where $file is a plain request parameter.
 * A crafted value (base64_encode('../outside/local.xml')) resolved outside var/tmp once concatenated, and that
 * escaped path reached file_exists() and then Installer_Model_Installer_Update::checkPermissions()/copyPackage().
 * basename() on the decoded value now keeps it a plain filename, so it can never carry a `../` component.
 *
 * Installer_Model_Installer_Module_Parser::setFile() had the same shape of gap one layer down: it only contained
 * the *extraction* directory (derived from pathinfo($file)['filename'], basename-only by construction) and never
 * checked the *source* file itself. It now resolves $file with Siberian\SafePath::file() against the tmp base.
 *
 * This suite's bootstrap loads Zend and the composer vendor tree only, no database and no full app (see
 * bootstrap.php). _sendJson() of Backoffice_Controller_Default reaches the database (Backoffice_Model_Notification)
 * and Installer_Model_Installer_Update::checkPermissions()/copyPackage() reach the real installer/parser stack, so
 * both are stubbed out below exactly like AdminLoginAsTest does for Admin_Model_Admin. What is exercised is the
 * real, unmodified controller class and its real Zend_Controller_Request_Http - only the DB/installer-touching
 * leaves are replaced.
 */
$root = dirname(__DIR__, 3) . '/siberian';
$modules = $root . '/app/sae/modules';

require_once $modules . '/Core/Model/Exporter.php';
require_once $modules . '/Core/Controller/Default/Abstract.php';
require_once $modules . '/Core/Controller/Default.php';
require_once $modules . '/Backoffice/Controller/Default.php';
require_once $modules . '/Core/Model/Directory.php';
require_once $root . '/lib/Siberian/SafePath.php';

if (!function_exists('__')) {
    function __($text)
    {
        $args = array_slice(func_get_args(), 1);
        return $args === [] ? $text : vsprintf($text, $args);
    }
}

/**
 * A pure string-level ".." collapse, equivalent to what the kernel/realpath would do when walking the path -
 * used instead of realpath()/file_exists() in the one test below that reconstructs the pre-fix, vulnerable
 * expression: this sandbox's own filesystem policy refuses to resolve a real ".." traversal through a directory
 * literally named ".../var/tmp" (by design, it is watching for exactly this shape of escape), which would make a
 * real realpath() call there pass for the wrong reason - never because the string-level path was safe.
 */
function it_collapse(string $path): string
{
    $parts = [];
    foreach (explode('/', $path) as $segment) {
        if ($segment === '' || $segment === '.') {
            continue;
        }
        if ($segment === '..') {
            array_pop($parts);
            continue;
        }
        $parts[] = $segment;
    }
    return '/' . implode('/', $parts);
}

// A DB-free, log-free stand-in for \Siberian\Exception, used only if the real one (which logs via
// Siberian\Utils/Siberian\Debug) was never loaded in this process.
if (!class_exists('Siberian\\Exception', false)) {
    eval('namespace Siberian { class Exception extends \Exception {} }');
}
// The legacy, un-namespaced alias copyAction() still throws (see siberian/lib/Siberian/Stubs.php for the real one).
if (!class_exists('Siberian_Exception', false)) {
    class Siberian_Exception extends \Exception
    {
    }
}

// A DB-free stand-in for Installer_Model_Installer_Update: records what it was asked to act on instead of
// really parsing/copying a package.
if (!class_exists('Installer_Model_Installer_Update', false)) {
    class Installer_Model_Installer_Update
    {
        public static $checkPermissionsCalls = [];
        public static $copyPackageCalls = [];

        public static function checkPermissions($file)
        {
            self::$checkPermissionsCalls[] = $file;
        }

        public static function copyPackage($file)
        {
            self::$copyPackageCalls[] = $file;
        }
    }
}

require_once $modules . '/Installer/controllers/Backoffice/ModuleController.php';

/**
 * Same controller, with only the DB-touching _sendJson() replaced by a recorder. checkpermissionsAction() and
 * copyAction() are the real, unmodified method bodies of Installer_Backoffice_ModuleController.
 */
class TestableInstallerModuleController extends Installer_Backoffice_ModuleController
{
    public $jsonCalls = [];

    public function _sendJson($payload, $options = JSON_PRETTY_PRINT)
    {
        $this->jsonCalls[] = $payload;
    }
}

/** @return TestableInstallerModuleController wired with a real Zend_Controller_Request_Http for $params. */
function it_make_controller(array $params): TestableInstallerModuleController
{
    $request = new Zend_Controller_Request_Http();
    $request->setParams($params);

    $controller = (new ReflectionClass(TestableInstallerModuleController::class))->newInstanceWithoutConstructor();
    $controller->setRequest($request);

    return $controller;
}

/**
 * A fresh var/tmp + a sibling "var/outside" directory, wired into Core_Model_Directory. "var/outside" (not a
 * top-level "outside") is exactly where base64_decode('../outside/local.xml') lands once concatenated onto
 * .../var/tmp - a single ".." only cancels the "tmp" segment - and it is still, as intended, outside the var/tmp
 * directory the code means to contain the package to.
 */
function it_fixture(): array
{
    $root = sys_get_temp_dir() . '/installer-traversal-' . getmypid() . '-' . bin2hex(random_bytes(4));
    mkdir($root . '/var/tmp', 0777, true);
    mkdir($root . '/var/outside', 0777, true);
    Core_Model_Directory::setBasePath($root);

    return [$root, $root . '/var/tmp'];
}

function it_rm(string $dir): void
{
    if (!is_dir($dir)) {
        return;
    }
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $file) {
        $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
    }
    rmdir($dir);
}

$sourceOfMethod = function (string $file, string $method): string {
    $source = file_get_contents($file);
    $start = strpos($source, "function $method(");
    t_true($start !== false, "$method found in $file");
    $next = strpos($source, "    public function ", $start + 1);
    return substr($source, $start, ($next !== false ? $next : strlen($source)) - $start);
};

return [
    'checkpermissionsAction: the pre-fix expression really did escape var/tmp (the bug this closes)' => function () {
        [$root, $tmp] = it_fixture();
        $evil = base64_encode('../outside/local.xml');

        // The exact expression the controller used before the fix, reimplemented here only to prove that it
        // really did resolve outside var/tmp once the ".." is walked - this is the vulnerability, not the fix.
        $oldStyleFile = Core_Model_Directory::getTmpDirectory(true) . "/" . base64_decode($evil);
        t_equal(it_collapse($root . '/var/outside/local.xml'), it_collapse($oldStyleFile), 'old expression escapes to the sibling file');
        t_true(strpos(it_collapse($oldStyleFile), it_collapse($tmp) . '/') !== 0, 'the resolved path is not under var/tmp at all'); // FRAGILE-OK: a prefix check on a collapsed path, the same containment style SafePath and Parser::setFile() itself use

        it_rm($root);
    },

    'checkpermissionsAction: a ../-laden filename is contained to var/tmp, the outside file is never reached' => function () {
        [$root, $tmp] = it_fixture();
        file_put_contents($root . '/var/outside/local.xml', 'secret, outside var/tmp');
        Installer_Model_Installer_Update::$checkPermissionsCalls = [];

        $evil = base64_encode('../outside/local.xml');
        $controller = it_make_controller(['file' => $evil]);
        $controller->checkpermissionsAction();

        t_equal([], Installer_Model_Installer_Update::$checkPermissionsCalls, 'checkPermissions() is never called with the escaped file');
        t_equal(1, count($controller->jsonCalls));
        t_equal(true, $controller->jsonCalls[0]['error'] ?? null, 'answered as an error (file not found), not as a successful permission check');
        // Not asserting on the message text: this suite's regression files share one PHP process (run.php requires
        // every *Test.php to collect its tests), and another file may already have defined a single-arg __()
        // stub, which would silently drop the %s argument - a suite-wide hazard, not something about this fix.

        it_rm($root);
    },

    'checkpermissionsAction: a deeper traversal and an absolute path are contained the same way' => function () {
        [$root, $tmp] = it_fixture();
        mkdir($root . '/a/b/c', 0777, true);
        Installer_Model_Installer_Update::$checkPermissionsCalls = [];

        foreach (['../../etc/passwd', '../a/b/c/x.zip', '/etc/passwd'] as $payload) {
            $controller = it_make_controller(['file' => base64_encode($payload)]);
            $controller->checkpermissionsAction();
            t_equal(1, count($controller->jsonCalls), $payload);
            t_equal(true, $controller->jsonCalls[0]['error'] ?? null, $payload);
        }
        t_equal([], Installer_Model_Installer_Update::$checkPermissionsCalls, 'none of them ever reached checkPermissions()');

        it_rm($root);
    },

    'checkpermissionsAction: a plain filename inside var/tmp still works exactly as before' => function () {
        [$root, $tmp] = it_fixture();
        file_put_contents($tmp . '/package.zip', 'a real package');
        Installer_Model_Installer_Update::$checkPermissionsCalls = [];

        $controller = it_make_controller(['file' => base64_encode('package.zip')]);
        $controller->checkpermissionsAction();

        t_equal([$tmp . '/package.zip'], Installer_Model_Installer_Update::$checkPermissionsCalls, 'the real, contained path is passed through unchanged');
        t_equal(1, count($controller->jsonCalls));
        t_equal(true, $controller->jsonCalls[0]['success'] ?? null, 'no regression for a legitimate filename');

        it_rm($root);
    },

    'copyAction: a ../-laden filename is contained to var/tmp, the outside file is never reached' => function () {
        [$root, $tmp] = it_fixture();
        file_put_contents($root . '/var/outside/local.xml', 'secret, outside var/tmp');
        Installer_Model_Installer_Update::$copyPackageCalls = [];

        $evil = base64_encode('../outside/local.xml');
        $controller = it_make_controller(['file' => $evil]);
        $controller->copyAction();

        t_equal([], Installer_Model_Installer_Update::$copyPackageCalls, 'copyPackage() is never called with the escaped file');
        t_equal(1, count($controller->jsonCalls));
        t_equal(1, $controller->jsonCalls[0]['error'] ?? null);

        it_rm($root);
    },

    'copyAction: a plain filename inside var/tmp still works exactly as before' => function () {
        [$root, $tmp] = it_fixture();
        file_put_contents($tmp . '/package.zip', 'a real package');
        Installer_Model_Installer_Update::$copyPackageCalls = [];

        $controller = it_make_controller(['file' => base64_encode('package.zip')]);
        $controller->copyAction();

        t_equal([$tmp . '/package.zip'], Installer_Model_Installer_Update::$copyPackageCalls);
        t_equal(1, $controller->jsonCalls[0]['success'] ?? null);

        it_rm($root);
    },

    'the controller methods decode the request value through basename() before building the path' => function () use ($modules, $sourceOfMethod) {
        $file = $modules . '/Installer/controllers/Backoffice/ModuleController.php';
        foreach (['checkpermissionsAction', 'copyAction'] as $method) {
            $body = $sourceOfMethod($file, $method);
            t_true(strpos($body, 'basename(base64_decode($file))') !== false, "$method: basename() wraps the decoded value"); // FRAGILE-OK: source wiring check, same style as Issue859LicenseTest/ModuleQuarantineTest; the behavioural tests above already exercise the real method
            t_true(
                strpos($body, 'basename(base64_decode($file))') < strpos($body, 'getTmpDirectory(true)'),
                "$method: basename() runs before the tmp path is built"
            );
        }
    },

    "Installer_Model_Installer_Module_Parser::setFile() contains the source file itself, not just the extraction directory" => function () use ($root) {
        $file = $root . '/app/sae/modules/Installer/Model/Installer/Module/Parser.php';
        $source = file_get_contents($file);
        $start = strpos($source, 'function setFile(');
        t_true($start !== false, 'setFile found');
        $next = strpos($source, '    public function ', $start + 1);
        $body = substr($source, $start, ($next !== false ? $next : strlen($source)) - $start);

        t_true(strpos($body, 'SafePath::file($file, [$baseTmp])') !== false, 'the source file is resolved against the tmp base with SafePath'); // FRAGILE-OK: source wiring check; Core_Model_Default drags in too much to instantiate the real Parser here, see SafePathTest for SafePath's own behavioural coverage
        t_true(strpos($body, '$this->_tmp_file = $realFile;') !== false, 'the resolved real path is what is kept and used downstream (extract()\'s exec/unzip), not the raw caller value'); // FRAGILE-OK: same as above
        t_true(
            strpos($body, 'SafePath::file(') < strpos($body, "_module_name = \$infos['filename']"),
            'the source file is contained before its basename is even derived for the extraction directory'
        );
    },
];
