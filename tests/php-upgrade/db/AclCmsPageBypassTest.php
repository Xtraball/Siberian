<?php
/**
 * Tier 1: Acl_Model_Acl::isAllowed() against a real database.
 *
 * `cms/application_page/{editpost,addblock}` used to carry a hardcoded
 * `//TEMP : bypassing ACL for cms feature because of inbox dependencies` that returned
 * `true` unconditionally, for every role, regardless of permissions. Investigation:
 *   - The `//TEMP` comment and the two early returns were already present in the very
 *     first commit of this file (2017-11-09, "feat: app, cli import"); the history
 *     carries no earlier explanation of "inbox dependencies" to recover.
 *   - No "Inbox" feature/module exists in this core repo; "inbox" is the feature code
 *     of a premium marketplace module (not shipped here).
 *   - `cms/application_page/editpost` and `addblock` (both @deprecated, superseded by
 *     `editpostv2`, which carries no such bypass) are ordinary authenticated backoffice
 *     AJAX actions, not a system/no-role context.
 *   - The ACL resource normally gating this shared controller, `feature_custom_page`
 *     (its `url` is `cms/application_page/*`, Acl/resources/db/data/acl.php via
 *     Application_Model_Option::desktop_uri), only belongs to the "Custom Page"
 *     feature. But the very same controller/template is reused by other features
 *     directly: Places_ApplicationController::loadformAction() renders the CMS page
 *     editor partial `cms/application/page/edit.phtml` itself (same form, same
 *     `cms/application_page/editpost` submit target) to save a Place's content.
 *   - So a role with "Places" granted but "Custom Page" denied was a real, working
 *     combination the hardcoded bypass kept alive: a plain removal (deny unless
 *     `feature_custom_page` is granted) would regress it.
 * The fix: resolve the feature that actually owns the `value_id` being edited (via
 * Application_Model_Option_Value -> Application_Model_Option) and check that feature's
 * own `feature_<code>` ACL resource, the same convention already used elsewhere
 * (Application_Model_Application_Abstract::isFeatureAllowed()), instead of allowing
 * everyone. No resolvable owning feature (missing/unknown value_id) fails closed.
 */
require_once dirname(__DIR__) . '/db/bootstrap.php';

// Normally set by Core_Controller_Default_Abstract once an app's theme is known; the "flat" theme is the one every
// template touched by this fix (cms/application/page/edit.phtml, places/application/edit.phtml) is loaded from.
defined('DESIGN_CODE') || define('DESIGN_CODE', 'flat');

$siberian = dirname(__DIR__, 3) . '/siberian';

$schemas = [
    'acl_role' => $siberian . '/app/sae/modules/Acl/resources/db/schema/acl_role.php',
    'acl_resource' => $siberian . '/app/sae/modules/Acl/resources/db/schema/acl_resource.php',
    'acl_resource_role' => $siberian . '/app/sae/modules/Acl/resources/db/schema/acl_resource_role.php',
    'application_option' => $siberian . '/app/sae/modules/Application/resources/db/schema/application_option.php',
    'application_option_value' => $siberian . '/app/sae/modules/Application/resources/db/schema/application_option_value.php',
];

/** A stand-in for the single thing Acl_Model_Acl::prepare() reads off Admin_Model_Admin. */
class T_Acl_Admin
{
    /** @var int */
    private $roleId;

    public function __construct(int $roleId)
    {
        $this->roleId = $roleId;
    }

    public function getRoleId()
    {
        return $this->roleId;
    }
}

/** @return Zend_Db_Adapter_Abstract a database with every table this test needs */
$fresh = static function () use ($schemas): Zend_Db_Adapter_Abstract {
    $db = t_db_fresh();
    Zend_Registry::set('db', $db);
    foreach ($schemas as $table => $schemaFile) {
        t_db_sync($table, $schemaFile);
    }

    return $db;
};

/** Registers a feature's ACL gate (acl_resource row) and returns its resource_id. */
$addResource = static function (Zend_Db_Adapter_Abstract $db, string $code, string $url): int {
    $db->insert('acl_resource', ['code' => $code, 'label' => $code, 'url' => $url]);

    return (int) $db->lastInsertId();
};

/** Creates a role, optionally denying it a set of already-registered resource codes. Returns the role_id. */
$addRole = static function (Zend_Db_Adapter_Abstract $db, array $deniedResourceCodes = []): int {
    static $n = 0;
    ++$n;
    $db->insert('acl_role', ['code' => 'role' . $n, 'label' => 'Role ' . $n]);
    $roleId = (int) $db->lastInsertId();

    foreach ($deniedResourceCodes as $resourceCode) {
        $resourceId = (int) $db->fetchOne('SELECT resource_id FROM acl_resource WHERE code = ?', [$resourceCode]);
        t_true($resourceId > 0, "precondition: resource $resourceCode is registered");
        $db->insert('acl_resource_role', ['resource_id' => $resourceId, 'role_id' => $roleId]);
    }

    return $roleId;
};

/** Installs an Application_Model_Option (a feature definition), returns its option_id. */
$addOption = static function (Zend_Db_Adapter_Abstract $db, string $code, string $desktopUri): int {
    $db->insert('application_option', [
        'category_id' => 1,
        'library_id' => 1,
        'icon_id' => 1,
        'code' => $code,
        'name' => $code,
        'model' => 'Cms_Model_Application_Page',
        'desktop_uri' => $desktopUri,
        'mobile_uri' => $desktopUri,
    ]);

    return (int) $db->lastInsertId();
};

/** Installs an Application_Model_Option_Value (one app's instance of a feature), returns its value_id. */
$addOptionValue = static function (Zend_Db_Adapter_Abstract $db, int $optionId): int {
    $db->insert('application_option_value', [
        'app_id' => 1,
        'option_id' => $optionId,
    ]);

    return (int) $db->lastInsertId();
};

/** Builds a ready Acl_Model_Acl for the given role, the way Admin_Controller_Default::init() does. */
$aclFor = static function (int $roleId): Acl_Model_Acl {
    return (new Acl_Model_Acl())->prepare(new T_Acl_Admin($roleId));
};

return [
    'editpost: a role without the Custom Page feature is denied saving a Custom Page value' =>
        function () use ($fresh, $addResource, $addOption, $addOptionValue, $addRole, $aclFor) {
            $db = $fresh();
            $addResource($db, 'feature_custom_page', 'cms/application_page/*');
            $customPageOption = $addOption($db, 'custom_page', 'cms/application_page/');
            $valueId = $addOptionValue($db, $customPageOption);

            $deniedRole = $addRole($db, ['feature_custom_page']);

            $resource = ['module' => 'cms', 'controller' => 'application_page', 'action' => 'editpost'];
            t_true(
                !$aclFor($deniedRole)->isAllowed($resource, $valueId),
                'denied: the old "//TEMP" bypass used to let every role through here'
            );
        },

    'editpost: a role with the Custom Page feature is still allowed (no regression for the legitimate case)' =>
        function () use ($fresh, $addResource, $addOption, $addOptionValue, $addRole, $aclFor) {
            $db = $fresh();
            $addResource($db, 'feature_custom_page', 'cms/application_page/*');
            $customPageOption = $addOption($db, 'custom_page', 'cms/application_page/');
            $valueId = $addOptionValue($db, $customPageOption);

            $allowedRole = $addRole($db); // nothing denied

            $resource = ['module' => 'cms', 'controller' => 'application_page', 'action' => 'editpost'];
            t_true(
                $aclFor($allowedRole)->isAllowed($resource, $valueId),
                'allowed: a role that actually has Custom Page access keeps saving it'
            );
        },

    'addblock: the same resource gate applies as editpost (both were bypassed the same way)' =>
        function () use ($fresh, $addResource, $addOption, $addOptionValue, $addRole, $aclFor) {
            $db = $fresh();
            $addResource($db, 'feature_custom_page', 'cms/application_page/*');
            $customPageOption = $addOption($db, 'custom_page', 'cms/application_page/');
            $valueId = $addOptionValue($db, $customPageOption);

            $deniedRole = $addRole($db, ['feature_custom_page']);
            $allowedRole = $addRole($db);

            $resource = ['module' => 'cms', 'controller' => 'application_page', 'action' => 'addblock'];
            t_true(!$aclFor($deniedRole)->isAllowed($resource, $valueId), 'denied, same as editpost');
            t_true($aclFor($allowedRole)->isAllowed($resource, $valueId), 'allowed, same as editpost');
        },

    'editpost: a role without Custom Page but with Places still saves a Place (Places reuses this same controller)' =>
        function () use ($fresh, $addResource, $addOption, $addOptionValue, $addRole, $aclFor) {
            $db = $fresh();
            $addResource($db, 'feature_custom_page', 'cms/application_page/*');
            $addResource($db, 'feature_places', 'places/application/*');
            $addOption($db, 'custom_page', 'cms/application_page/');
            $placesOption = $addOption($db, 'places', 'places/application/');
            // Places_ApplicationController::loadformAction() renders the CMS page editor for this value_id,
            // whose form posts back to cms/application_page/editpost: the resource module/controller/action
            // triple is the CMS one even though the feature being edited is Places.
            $placeValueId = $addOptionValue($db, $placesOption);

            // Denied the Custom Page feature outright, Places is untouched.
            $roleWithPlacesOnly = $addRole($db, ['feature_custom_page']);

            $resource = ['module' => 'cms', 'controller' => 'application_page', 'action' => 'editpost'];
            t_true(
                $aclFor($roleWithPlacesOnly)->isAllowed($resource, $placeValueId),
                'allowed: Places access must not be blocked by a Custom Page denial on the shared endpoint'
            );
        },

    'editpost: no resolvable owning feature (bad/missing value_id) fails closed, not open' =>
        function () use ($fresh, $addResource, $addRole, $aclFor) {
            $db = $fresh();
            $addResource($db, 'feature_custom_page', 'cms/application_page/*');
            $role = $addRole($db); // nothing denied: the old bypass, and a naive "allow by default", both say yes

            $resource = ['module' => 'cms', 'controller' => 'application_page', 'action' => 'editpost'];
            t_true(!$aclFor($role)->isAllowed($resource, null), 'missing value_id: denied');
            t_true(!$aclFor($role)->isAllowed($resource, 999999), 'value_id that does not exist: denied');
        },
];
