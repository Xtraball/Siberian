<?php
/**
 * Admin_Backoffice_ListController::loginasAction() impersonates another admin account. It used to be reachable
 * via a plain GET, "authenticated" only by comparing a `key` param to sha1($admin->getFirstname() . $admin->getId()).
 * That is not a secret: both values are visible in the very admin list this action's link is rendered from (see
 * findallAction(), which still sends 'key' in its payload for that legacy link markup), and admin ids are small and
 * sequential. A crafted link (an <img src>, a tracking pixel, a phishing email) clicked by an already-logged-in
 * backoffice user could trigger it cross-origin. The real authorization boundary is, and always was, the backoffice
 * session login that Backoffice_Controller_Default::init() already requires for every action in this controller;
 * the sha1 check added no protection on top of it. The fix requires POST (closing the GET/CSRF-reachability gap)
 * and drops the sha1 comparison rather than replacing it with a stronger-looking but equally decorative token.
 * deleteAction() gets the same isPost() guard as a one-line companion fix (deleting an admin should never be
 * GET-triggerable either).
 *
 * This suite's bootstrap loads Zend and the composer vendor tree only, no database and no full app (see
 * bootstrap.php). _sendJson() of Backoffice_Controller_Default reaches the database (Backoffice_Model_Notification),
 * and the success path of loginasAction()/deleteAction() reaches Admin_Model_Admin::find(), so both are stubbed out
 * below (TestableListController overrides the dispatch helpers; Admin_Model_Admin is a local stand-in, loaded only
 * if the real one is not already in memory). What is exercised is the real, unmodified controller class and its
 * real Zend_Controller_Request_Http - only the DB-touching leaves are replaced.
 */
$root = dirname(__DIR__, 3) . '/siberian';
$modules = $root . '/app/sae/modules';

require_once $modules . '/Core/Model/Exporter.php';
require_once $modules . '/Core/Controller/Default/Abstract.php';
require_once $modules . '/Core/Controller/Default.php';
require_once $modules . '/Backoffice/Controller/Default.php';
require_once $modules . '/Admin/controllers/Backoffice/ListController.php';
require_once $root . '/lib/Siberian/Input.php';

if (!function_exists('__')) {
    function __($text)
    {
        return $text;
    }
}

// A DB-free stand-in for Admin_Model_Admin, used only if the real class was never loaded in this process.
if (!class_exists('Admin_Model_Admin', false)) {
    class Admin_Model_Admin
    {
        public static $findCalls = [];
        public static $existingIds = [];

        private $id;
        private $firstname = 'Test';

        public function find($id)
        {
            self::$findCalls[] = $id;
            $this->id = in_array((int) $id, self::$existingIds, true) ? (int) $id : null;

            return $this;
        }

        public function getId()
        {
            return $this->id;
        }

        public function getFirstname()
        {
            return $this->firstname;
        }
    }
}

// A DB-free stand-in for Core_Model_Session, used only if the real class was never loaded in this process.
if (!class_exists('Core_Model_Session', false)) {
    class Core_Model_Session
    {
        const TYPE_ADMIN = 'admin';

        public static $lastAdminSet;

        public function __construct($type = null)
        {
        }

        public function resetInstance()
        {
            return $this;
        }

        public function setAdmin($admin)
        {
            self::$lastAdminSet = $admin;

            return $this;
        }
    }
}

/**
 * Same controller, with the only two DB-touching dispatch helpers it can reach from loginasAction()/deleteAction()
 * replaced by recorders. Everything else (the guard, the admin_id handling, the admin lookup call) is the real,
 * unmodified method body of Admin_Backoffice_ListController.
 */
class TestableAdminLoginAsController extends Admin_Backoffice_ListController
{
    public $jsonCalls = [];
    public $redirected = false;
    public $jsonBodyCalls = 0;

    public function _sendJson($payload, $options = JSON_PRETTY_PRINT)
    {
        $this->jsonCalls[] = $payload;
    }

    protected function _redirect($url, array $options = [])
    {
        $this->redirected = true;
    }

    protected function _jsonBody()
    {
        $this->jsonBodyCalls++;

        return null;
    }
}

/** @return TestableAdminLoginAsController wired with a real Zend_Controller_Request_Http for $method/$params. */
$makeController = function (string $method, array $params): TestableAdminLoginAsController {
    $_SERVER['REQUEST_METHOD'] = $method;
    $request = new Zend_Controller_Request_Http();
    $request->setParams($params);

    $controller = (new ReflectionClass(TestableAdminLoginAsController::class))->newInstanceWithoutConstructor();
    $controller->setRequest($request);

    return $controller;
};

$sourceOfMethod = function (string $method): string {
    $file = dirname(__DIR__, 3) . '/siberian/app/sae/modules/Admin/controllers/Backoffice/ListController.php';
    $source = file_get_contents($file);
    $start = strpos($source, "function $method(");
    t_true($start !== false, "$method found in source");
    $next = strpos($source, "    public function ", $start + 1);
    return substr($source, $start, ($next !== false ? $next : strlen($source)) - $start);
};

return [
    'loginasAction: a GET request is rejected before any impersonation runs' => function () use ($makeController) {
        Admin_Model_Admin::$findCalls = [];
        Admin_Model_Admin::$existingIds = [1];
        // Even a key that matches the old sha1(firstname . id) scheme must not help a GET request through.
        $key = sha1('Test1');

        $controller = $makeController('GET', ['admin_id' => '1', 'key' => $key]);
        $controller->loginasAction();

        t_equal(1, count($controller->jsonCalls), 'one response sent');
        t_equal('method_not_allowed', $controller->jsonCalls[0]['code'] ?? null, 'rejected as method_not_allowed');
        t_equal(false, $controller->redirected, 'never impersonates on GET');
        t_equal([], Admin_Model_Admin::$findCalls, 'the admin lookup is never reached on GET');
    },

    'loginasAction: a POST request with a valid admin_id succeeds on session auth alone, no key needed' => function () use ($makeController) {
        Admin_Model_Admin::$findCalls = [];
        Admin_Model_Admin::$existingIds = [1];

        $controller = $makeController('POST', ['admin_id' => '1']);
        $controller->loginasAction();

        t_equal([], $controller->jsonCalls, 'no rejection sent');
        t_equal(true, $controller->redirected, 'impersonates on a plain POST, no key param at all');
        t_equal([1], Admin_Model_Admin::$findCalls, 'the admin lookup ran');
    },

    'loginasAction: a POST request with a garbage key still succeeds - the key is not checked anymore' => function () use ($makeController) {
        Admin_Model_Admin::$findCalls = [];
        Admin_Model_Admin::$existingIds = [1];

        $controller = $makeController('POST', ['admin_id' => '1', 'key' => 'not-a-real-token-at-all']);
        $controller->loginasAction();

        t_equal(true, $controller->redirected, 'a wrong/garbage key does not block a POST; only the session login does');
    },

    'loginasAction: a POST for an admin that does not exist impersonates nobody' => function () use ($makeController) {
        Admin_Model_Admin::$findCalls = [];
        Admin_Model_Admin::$existingIds = [];

        $controller = $makeController('POST', ['admin_id' => '999']);
        $controller->loginasAction();

        t_equal(false, $controller->redirected, 'no admin found, no impersonation');
    },

    'loginasAction: the old sha1(firstname . id) comparison is gone from the method body' => function () use ($sourceOfMethod) {
        $body = $sourceOfMethod('loginasAction');
        t_true(strpos($body, 'sha1(') === false, 'no sha1-derived key compared anymore');
        t_true(strpos($body, "getParam('key'") === false, 'the key param is no longer read');
        t_true(strpos($body, 'isPost()') !== false, 'the POST guard is present');
        t_true(strpos($body, 'isPost()') < strpos($body, 'Admin_Model_Admin'), 'the POST guard runs before the admin lookup');
    },

    'deleteAction: a GET request is rejected before the JSON body is ever read' => function () use ($makeController) {
        $controller = $makeController('GET', ['admin_id' => '1']);
        $controller->deleteAction();

        t_equal(1, count($controller->jsonCalls), 'one response sent');
        t_equal('method_not_allowed', $controller->jsonCalls[0]['code'] ?? null, 'rejected as method_not_allowed');
        t_equal(0, $controller->jsonBodyCalls, '_jsonBody() (and so any delete) is never reached on GET');
    },

    'deleteAction: a POST request is accepted and reads the JSON body as before' => function () use ($makeController) {
        $controller = $makeController('POST', []);
        $controller->deleteAction();

        t_equal([], $controller->jsonCalls, 'no method_not_allowed rejection on POST');
        t_equal(1, $controller->jsonBodyCalls, '_jsonBody() is still reached on POST, same as before the fix');
    },

    'deleteAction: the POST guard runs before the JSON body is read' => function () use ($sourceOfMethod) {
        $body = $sourceOfMethod('deleteAction');
        t_true(strpos($body, 'isPost()') !== false, 'the POST guard is present');
        t_true(strpos($body, 'isPost()') < strpos($body, '_jsonBody()'), 'the POST guard runs before _jsonBody()');
    },
];
