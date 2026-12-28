<?php
/**
 * Customer_Mobile_AccountController::savepostAction() (used for both registration and
 * profile-update, it is the one action behind both) used to pass the ENTIRE raw POST body
 * straight to Customer_Model_Customer::setData($datas). Core_Model_Default_Abstract::setData()
 * does a full replace of its internal $_data when given an array (only `id` was re-pinned, and
 * only when the object already had one), so every column the `customer` table schema defines -
 * including can_access_locked_features (the premium/locked-feature gate), is_active, is_deleted,
 * app_id, gdpr_token and session_uuid - was reachable from a client-controlled field of the same
 * name, with nothing to stop it. A profile-edit request that added e.g.
 * can_access_locked_features=1 alongside a legitimate firstname change unlocked premium features
 * for the submitting customer themselves.
 *
 * The fix whitelists the fields a customer may legitimately set about themselves
 * (Customer_Mobile_AccountController::ALLOWED_PROFILE_FIELDS) and filters $datas down to that
 * list right before the setData() call that reaches the model; $datas itself is left untouched
 * so every other read in the method (confirm_password, old_password, email, referer, the `id`
 * mismatch guard, ...) keeps working exactly as before.
 *
 * This suite's bootstrap loads Zend and the composer vendor tree only, no database and no full
 * app (see bootstrap.php). savepostAction() reaches the database through `new
 * Customer_Model_Customer()` (email-uniqueness lookups) and through $customer->save(), so a
 * DB-free stand-in for Customer_Model_Customer is provided below (guarded by class_exists, like
 * this suite's other stand-ins) - it still extends the real Core_Model_Default_Abstract, so the
 * real setData()/getData() (where the vulnerability lives) run completely unmodified; only the
 * two DB-touching leaves (find(), save()) and the two leaves that depend on optional vendor
 * libraries not needed for this test (getName(), getBaseImagePath()) are replaced. What is
 * exercised is the real, unmodified Customer_Mobile_AccountController::savepostAction() and its
 * real Zend_Controller_Request_Http.
 */
$root = dirname(__DIR__, 3) . '/siberian';
$modules = $root . '/app/sae/modules';

require_once $modules . '/Core/Model/Exporter.php';
require_once $modules . '/Core/Model/Default/Abstract.php';
require_once $modules . '/Core/Model/Base.php';
if (!class_exists('Core_Model_Default', false)) {
    class_alias(\Core\Model\Base::class, 'Core_Model_Default');
}
require_once $modules . '/Core/Model/Lib/String.php';
require_once $modules . '/Core/Controller/Default/Abstract.php';
require_once $modules . '/Core/Controller/Default.php';
require_once $modules . '/Application/Controller/Mobile/Default.php';
require_once $root . '/lib/Siberian/Account.php';
require_once $modules . '/Customer/controllers/Mobile/AccountController.php';

if (!function_exists('__')) {
    function __($text)
    {
        return $text;
    }
}

if (!defined('APPLICATION_TYPE')) {
    define('APPLICATION_TYPE', 'mobile');
}

// getSession()/_getSession() both fall back to Core_Model_Session::TYPE_ADMIN (value 'front')
// when SESSION_TYPE is undefined - but if another regression file in this same run already
// defined its own DB-free Core_Model_Session stand-in (class names are process-global; "require"
// of every *Test.php happens before filtering, see run.php), that constant's value is whatever
// that stand-in declared, not the real class's. Pin SESSION_TYPE explicitly so the type this test
// stores its session under ('front', below) always matches what getSession() looks up, regardless
// of load order or of which Core_Model_Session ends up defined.
if (!defined('SESSION_TYPE')) {
    define('SESSION_TYPE', 'front');
}

// Core_Model_Default_Abstract::__construct() requires a "logger" registry entry.
if (!Zend_Registry::isRegistered('logger')) {
    Zend_Registry::set('logger', new class {
        public function __call($method, $args)
        {
            return null;
        }
    });
}

/**
 * A DB-free stand-in for Customer_Model_Customer, used only if the real class was never loaded
 * in this process. It extends the real Core_Model_Default_Abstract (so setData()/getData() -
 * the code under test - are completely real), and replaces only:
 *   - find(): the real one hits the database through getTable(); here it simply reports "not
 *     found", which is what every dummy lookup in savepostAction() needs.
 *   - save(): the real one hits the database through getTable()/_createRow(); here it just
 *     records the data that would have been persisted, so the test can inspect exactly what
 *     reached "save".
 *   - getName()/getBaseImagePath(): the real ones pull in the rock/sanitize library and
 *     Core_Model_Directory; savepostAction() only uses their return values to build a local
 *     variable it never acts on in the path this test exercises, so simple stand-ins are enough.
 *   - getCurrent(): the real static method reaches the database for metadatas/stripe info; this
 *     test's stand-in reads from a plain static slot the test controls directly.
 */
if (!class_exists('Customer_Model_Customer', false)) {
    class Customer_Model_Customer extends Core_Model_Default_Abstract
    {
        /** @var array[] every call to save(), in order, as the data that would have been persisted */
        public static $saveCalls = [];

        /** @var self|null what Customer_Model_Customer::getCurrent() reports as the logged-in customer */
        public static $currentForTest;

        public function find($id, $field = null)
        {
            $this->unsData();
            return $this;
        }

        public function save($sanityCheck = true)
        {
            self::$saveCalls[] = $this->getData();
            return $this;
        }

        public function getName()
        {
            return trim($this->getData('firstname') . ' ' . $this->getData('lastname'));
        }

        public function getBaseImagePath()
        {
            return '/tmp/mass-assignment-test-customer-images';
        }

        public function isSamePassword($password)
        {
            return $password === $this->getData('old_password_marker');
        }

        public static function getCurrent()
        {
            $customer = self::$currentForTest;
            if (!$customer || !$customer->getId()) {
                return ['is_logged_in' => false, 'isLoggedIn' => false];
            }

            return [
                'is_logged_in' => true,
                'isLoggedIn' => true,
                'id' => $customer->getId(),
                'firstname' => $customer->getData('firstname'),
            ];
        }
    }
}

/** A minimal stand-in session: getCustomer()/setCustomer() only, nothing else is reached. */
class MassAssignmentTestSession
{
    private $customer;

    public function __construct($customer)
    {
        $this->customer = $customer;
    }

    public function getCustomer()
    {
        return $this->customer;
    }

    public function setCustomer($customer)
    {
        $this->customer = $customer;
        return $this;
    }
}

/** Same controller, _sendJson() captured instead of sent. Everything else is the real method body. */
class TestableAccountController extends Customer_Mobile_AccountController
{
    public $jsonCalls = [];

    public function _sendJson($payload, $options = JSON_PRETTY_PRINT)
    {
        $this->jsonCalls[] = $payload;
    }

    // _getCustomer() builds its $context array (passed on to the empty Account::$extendedFields
    // registry, which this test never populates and so never actually reads it) with
    // $this->getApplication() - the real implementation reaches Application_Model_Application,
    // which needs a full app bootstrap. Not reached by anything this test asserts on.
    public function getApplication()
    {
        return null;
    }
}

/**
 * @param array $post simulated $_POST body
 * @param Customer_Model_Customer $sessionCustomer the already-logged-in customer
 * @return TestableAccountController
 */
$makeController = function (array $post, Customer_Model_Customer $sessionCustomer): TestableAccountController {
    $_POST = $post;
    $_SERVER['REQUEST_METHOD'] = 'POST';

    $request = new Zend_Controller_Request_Http();

    $session = new MassAssignmentTestSession($sessionCustomer);
    Core_Controller_Default_Abstract::setSession($session, 'front');
    Customer_Model_Customer::$currentForTest = $sessionCustomer;

    $controller = (new ReflectionClass(TestableAccountController::class))->newInstanceWithoutConstructor();
    $controller->setRequest($request);

    return $controller;
};

/** @return Customer_Model_Customer a stand-in customer already logged in, with pre-existing data */
$makeExistingCustomer = function (): Customer_Model_Customer {
    $customer = new Customer_Model_Customer();
    $customer->setData([
        'id' => 42,
        'firstname' => 'Ann',
        'lastname' => 'Smith',
        'email' => 'ann@example.com',
        'password' => 'existing-hash',
        'civility' => 'Mrs',
        'mobile' => '0600000000',
        'communication_agreement' => 0,
        'privacy_policy' => 1,
        'show_in_social_gaming' => 1,
        'can_access_locked_features' => 0,
        'is_active' => 1,
        'app_id' => 7,
    ]);
    return $customer;
};

return [
    'savepostAction: can_access_locked_features in the POST body does not land in the customer data' => function () use ($makeController, $makeExistingCustomer) {
        Customer_Model_Customer::$saveCalls = [];
        $existing = $makeExistingCustomer();

        $controller = $makeController([
            'firstname' => 'AnnEdited',
            'lastname' => 'Smith',
            'email' => 'ann@example.com',
            'can_access_locked_features' => 1,
            'is_active' => 0,
            'app_id' => 999,
            'gdpr_token' => 'stolen-token',
            'session_uuid' => 'hijacked-session',
        ], $existing);

        $controller->savepostAction();

        t_equal(1, count(Customer_Model_Customer::$saveCalls), 'save() was reached once');
        $persisted = Customer_Model_Customer::$saveCalls[0];

        t_true(
            !array_key_exists('can_access_locked_features', $persisted) || $persisted['can_access_locked_features'] != 1,
            'can_access_locked_features from the POST body never reaches the data that would be saved'
        );
        t_true(
            !array_key_exists('is_active', $persisted) || $persisted['is_active'] != 0,
            'is_active from the POST body never reaches the data that would be saved'
        );
        t_true(
            !array_key_exists('app_id', $persisted) || $persisted['app_id'] != 999,
            'app_id from the POST body never reaches the data that would be saved'
        );
        t_true(
            !array_key_exists('gdpr_token', $persisted) || $persisted['gdpr_token'] !== 'stolen-token',
            'gdpr_token from the POST body never reaches the data that would be saved'
        );
        t_true(
            !array_key_exists('session_uuid', $persisted) || $persisted['session_uuid'] !== 'hijacked-session',
            'session_uuid from the POST body never reaches the data that would be saved'
        );

        t_equal(1, count($controller->jsonCalls), 'one response sent');
        t_equal(1, $controller->jsonCalls[0]['success'] ?? null, 'the request itself still succeeds (only the sensitive fields are dropped)');
    },

    'savepostAction: the legitimate firstname change in the same request still goes through' => function () use ($makeController, $makeExistingCustomer) {
        Customer_Model_Customer::$saveCalls = [];
        $existing = $makeExistingCustomer();

        $controller = $makeController([
            'firstname' => 'AnnEdited',
            'lastname' => 'Smith',
            'email' => 'ann@example.com',
            'can_access_locked_features' => 1,
        ], $existing);

        $controller->savepostAction();

        $persisted = Customer_Model_Customer::$saveCalls[0];
        t_equal('AnnEdited', $persisted['firstname'], 'the legitimate firstname change is not collateral damage of the whitelist');
    },

    'savepostAction: id stays pinned to the session customer even though it is not in the whitelist' => function () use ($makeController, $makeExistingCustomer) {
        Customer_Model_Customer::$saveCalls = [];
        $existing = $makeExistingCustomer();

        $controller = $makeController([
            'firstname' => 'AnnEdited',
            'lastname' => 'Smith',
            'email' => 'ann@example.com',
        ], $existing);

        $controller->savepostAction();

        $persisted = Customer_Model_Customer::$saveCalls[0];
        t_equal(42, $persisted['id'], "setData()'s own id re-pinning still protects the primary key");
    },

    'savepostAction: a normal profile-update POST (legitimate fields only) still persists correctly' => function () use ($makeController, $makeExistingCustomer) {
        Customer_Model_Customer::$saveCalls = [];
        $existing = $makeExistingCustomer();

        $controller = $makeController([
            'firstname' => 'Annie',
            'lastname' => 'Smith',
            'email' => 'ann@example.com',
            'civility' => 'Ms',
            'mobile' => '0611111111',
            'communication_agreement' => 1,
            'show_in_social_gaming' => 1,
        ], $existing);

        $controller->savepostAction();

        t_equal(1, count(Customer_Model_Customer::$saveCalls), 'save() was reached once, no error thrown');
        $persisted = Customer_Model_Customer::$saveCalls[0];

        t_equal('Annie', $persisted['firstname'], 'firstname updates');
        t_equal('Ms', $persisted['civility'], 'civility updates');
        t_equal('0611111111', $persisted['mobile'], 'mobile updates');
        t_equal(1, $persisted['communication_agreement'], 'communication_agreement (a legitimate customer preference) updates');
        t_equal('ann@example.com', $persisted['email'], 'email is preserved');

        t_equal(1, count($controller->jsonCalls), 'one response sent');
        t_equal(1, $controller->jsonCalls[0]['success'] ?? null, 'the legitimate update reports success');
        t_equal(false, isset($controller->jsonCalls[0]['error']), 'no error is reported for a legitimate update');
    },

    'savepostAction: the whitelist excludes every privileged/internal customer column' => function () {
        $allowed = Customer_Mobile_AccountController::ALLOWED_PROFILE_FIELDS;

        foreach ([
            'id',
            'customer_id',
            'app_id',
            'can_access_locked_features',
            'is_active',
            'is_deleted',
            'gdpr_token',
            'session_uuid',
            'image',
            'is_custom_image',
            'password',
        ] as $sensitive) {
            t_true(!in_array($sensitive, $allowed, true), "$sensitive must not be in ALLOWED_PROFILE_FIELDS");
        }

        foreach (['firstname', 'lastname', 'email', 'civility', 'mobile', 'birthdate', 'nickname'] as $legitimate) {
            t_true(in_array($legitimate, $allowed, true), "$legitimate must be in ALLOWED_PROFILE_FIELDS");
        }
    },
];
