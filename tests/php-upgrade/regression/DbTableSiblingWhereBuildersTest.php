<?php
/**
 * Follow-up to DbTableBuildEqualityWhereTest.php (SIBERIAN-2026-03 / gh-1138, fixed by #1139).
 *
 * #1139 fixed Core_Model_Db_Table::findByArray()/findLastByArray() (and the Preview module's own
 * findByArray() override) by quoting the array KEY as a column identifier via
 * Core_Model_Db_Table::buildEqualityWhere() before using it in a WHERE clause. A follow-up review
 * found the exact same "iterate $key => $value, concatenate $key raw as the column, only bind
 * $value" shape still unescaped in sibling methods that #1139 did not touch:
 *
 *   1. Core_Model_Db_Table::findAll() / countAll() / _addFilters()
 *   2. Preview_Model_Db_Table_Preview::findAll() (its own findByArray() override WAS fixed by #1139)
 *   3. Admin_Model_Db_Table_Admin::findAllForBackoffice() (worse: $select->where($fKey, $fValue)
 *      silently drops $fValue and uses $fKey 100% verbatim when $fKey has no "?" - zero escaping)
 *   4. Catalog_Model_Db_Table_Product_Group_Value::findAll() and .../Group/Option/Value::findAll()
 *   5. Application_Model_Db_Table_Option_Value::findAll() / findAllWithOptionsInfos()
 *   6. Core_Model_Default_Abstract::fetchElement() (backtick-only quoting, not quoteIdentifier())
 *
 * None of these are reachable from a live endpoint today (every current caller passes a hardcoded
 * key), but each is dynamically confirmed exploitable against a crafted key, same shape as #1138.
 * This test proves each is now defeated by routing through buildEqualityWhere(), and that an
 * ordinary, legitimate call still returns the right rows (no functional regression).
 *
 * Same technique as DbTableBuildEqualityWhereTest.php: a real Zend_Db_Adapter_Pdo_Sqlite in-memory
 * database, with each table's constructor skipped via an anonymous subclass (adapter injected by
 * reflection), fetchAll()/fetchRow() overridden to assemble the real Select/string and run it
 * against the real engine - so this exercises the real, unmodified production methods.
 */
require_once dirname(__DIR__, 3) . '/siberian/app/sae/modules/Core/Model/Db/Table.php';
require_once dirname(__DIR__, 3) . '/siberian/app/sae/modules/Core/Model/Default/Abstract.php';
require_once dirname(__DIR__, 3) . '/siberian/app/sae/modules/Preview/Model/Db/Table/Preview.php';
require_once dirname(__DIR__, 3) . '/siberian/app/sae/modules/Admin/Model/Db/Table/Admin.php';
require_once dirname(__DIR__, 3) . '/siberian/app/sae/modules/Catalog/Model/Db/Table/Product/Group/Value.php';
require_once dirname(__DIR__, 3) . '/siberian/app/sae/modules/Catalog/Model/Db/Table/Product/Group/Option/Value.php';
require_once dirname(__DIR__, 3) . '/siberian/app/sae/modules/Application/Model/Db/Table/Option/Value.php';

function sqlisibs_db(): Zend_Db_Adapter_Pdo_Sqlite
{
    return new Zend_Db_Adapter_Pdo_Sqlite(['dbname' => ':memory:']);
}

function sqlisibs_inject_adapter($table, Zend_Db_Adapter_Pdo_Sqlite $db)
{
    $property = new ReflectionProperty(Zend_Db_Table_Abstract::class, '_db');
    $property->setAccessible(true);
    $property->setValue($table, $db);
    return $table;
}

/**
 * The vulnerable shape at these call sites (findAll()/countAll()/_addFilters(), the Preview and
 * Catalog findAll() overrides, Application's findAllWithOptionsInfos()) is `$quote . ' = ?'`: the
 * array KEY is concatenated completely raw, with no quoting of any kind (not even a backtick) -
 * unlike findByArray()'s pre-#1139 bug, which at least wrapped the key so an attacker needed a
 * stray quote to break out. Here the key does not need to break out of anything: it just needs to
 * be a self-contained boolean expression, so that appending " = ?" after it still parses.
 *
 * Paired with sqlisibs_true_value() as the bound value (always 1, never the test row's real data):
 * the vulnerable code turns "$column = $column = ?" into "($column = $column) = 1", i.e. "1 = 1" -
 * always true regardless of $column's actual value, so the leak does not depend on guessing a row
 * that happens to match a hardcoded literal.
 */
function sqlisibs_malicious(string $column): string
{
    return "{$column} = {$column}";
}

/** Bind this as the value for sqlisibs_malicious()'s key: see the comment above. */
function sqlisibs_true_value(): int
{
    return 1;
}

// --- 1. Core_Model_Db_Table::findAll() / countAll() / _addFilters() -------------------------

function sqlisibs_accounts_table(Zend_Db_Adapter_Pdo_Sqlite $db): Core_Model_Db_Table
{
    $db->query('CREATE TABLE accounts (id INTEGER, email TEXT, secret TEXT)');
    $db->query("INSERT INTO accounts (id, email, secret) VALUES (1, 'alice@example.com', 'alice-secret')");
    $db->query("INSERT INTO accounts (id, email, secret) VALUES (2, 'bob@example.com', 'bob-secret')");

    $table = new class extends Core_Model_Db_Table {
        public $captured;
        protected $_name = 'accounts';
        protected $_primary = 'id';

        public function __construct()
        {
        }

        public function fetchAll($where = null, $order = null, $count = null, $offset = null)
        {
            // findAll() passes an array of already-quoted fragments (ANDed together, same as the
            // real Zend_Db_Table_Abstract::fetchAll() does internally); countAll() passes a Select.
            $this->captured = $where;
            $sql = 'SELECT * FROM accounts';
            if (is_array($where)) {
                if (!empty($where)) {
                    $sql .= ' WHERE ' . implode(' AND ', $where);
                }
            } else if ($where !== null) {
                $sql .= ' WHERE ' . $where;
            }
            return $this->_db->fetchAll($sql);
        }

        public function addFiltersPublic($select, $filters)
        {
            return $this->_addFilters($select, $filters);
        }

        public function fetchRow($where = null, $order = null, $offset = null)
        {
            // fetchElement() passes a real Zend_Db_Table_Select (built via $db->select(), with no
            // explicit from() - Zend_Db_Table_Select::assemble() adds "FROM accounts" itself from
            // table metadata); findByArray()/findLastByArray() instead build and pass a plain
            // WHERE-fragment string. Run each as what it actually is.
            if ($where instanceof Zend_Db_Select) {
                return $this->_db->fetchRow((string) $where);
            }
            return $this->_db->fetchRow('SELECT * FROM accounts WHERE ' . $where);
        }
    };

    return sqlisibs_inject_adapter($table, $db);
}

return [

    'Core_Model_Db_Table::findAll(): a malicious array key no longer leaks every row' => function () {
        $table = sqlisibs_accounts_table(sqlisibs_db());

        $rows = $table->findAll([sqlisibs_malicious('id') => sqlisibs_true_value()]);

        t_true(count($rows) === 0, 'the injected self-comparison does not leak rows via findAll(): ' . var_export($table->captured, true));
    },

    'Core_Model_Db_Table::findAll(): an ordinary lookup still works exactly as before' => function () {
        $table = sqlisibs_accounts_table(sqlisibs_db());

        $rows = $table->findAll(['email' => 'alice@example.com']);
        t_true(count($rows) === 1, 'a normal field/value lookup is unaffected by the fix');
        t_equal('alice-secret', $rows[0]['secret'], 'the real row comes back, not a different one');

        $rowsIn = $table->findAll(['id' => [1, 2]]);
        t_true(count($rowsIn) === 2, 'an array value still builds a working IN (?) fragment');
    },

    'Core_Model_Db_Table::countAll(): a malicious array key no longer counts every row' => function () {
        $table = sqlisibs_accounts_table(sqlisibs_db());

        $count = $table->countAll([sqlisibs_malicious('id') => sqlisibs_true_value()]);

        t_true((int) $count === 0, 'the injected self-comparison does not inflate countAll()');
    },

    'Core_Model_Db_Table::countAll(): an ordinary count still works exactly as before' => function () {
        $table = sqlisibs_accounts_table(sqlisibs_db());

        $count = $table->countAll(['email' => 'alice@example.com']);
        t_true((int) $count === 1, 'a normal count is unaffected by the fix');
    },

    'Core_Model_Db_Table::_addFilters(): a malicious filter key no longer leaks every row' => function () {
        $table = sqlisibs_accounts_table(sqlisibs_db());

        $select = $table->getAdapter()->select()->from('accounts');
        $select = $table->addFiltersPublic($select, [sqlisibs_malicious('id') => sqlisibs_true_value()]);
        $rows = $table->getAdapter()->fetchAll($select);

        t_true(count($rows) === 0, "the injected self-comparison does not leak rows via _addFilters(): {$select}");
    },

    'Core_Model_Db_Table::_addFilters(): an ordinary filter still works exactly as before' => function () {
        $table = sqlisibs_accounts_table(sqlisibs_db());

        $select = $table->getAdapter()->select()->from('accounts');
        $select = $table->addFiltersPublic($select, ['email' => 'bob@example.com']);
        $rows = $table->getAdapter()->fetchAll($select);

        t_true(count($rows) === 1, 'a normal filter is unaffected by the fix');
        t_equal('bob-secret', $rows[0]['secret'], 'the real row comes back');
    },

    // --- 2. Preview_Model_Db_Table_Preview::findAll() --------------------------------------

    "Preview_Model_Db_Table_Preview::findAll(): a malicious array key no longer leaks rows" => function () {
        $db = sqlisibs_db();
        $db->query('CREATE TABLE application_option_preview (preview_id INTEGER, option_id INTEGER)');
        $db->query('CREATE TABLE application_option_preview_language (preview_id INTEGER, language_code TEXT, title TEXT, description TEXT, library_id INTEGER)');
        $db->query('INSERT INTO application_option_preview (preview_id, option_id) VALUES (1, 42)');
        $db->query("INSERT INTO application_option_preview_language (preview_id, language_code, title, description, library_id) VALUES (1, 'en', 'top-secret-title', 'desc', 1)");

        $table = new class extends Preview_Model_Db_Table_Preview {
            public $sql;

            public function __construct()
            {
            }

            public function fetchAll($select = null, $order = null, $count = null, $offset = null)
            {
                $this->sql = (string) $select;
                return $this->_db->fetchAll($this->sql);
            }
        };
        sqlisibs_inject_adapter($table, $db);

        $rows = $table->findAll([sqlisibs_malicious('option_id') => sqlisibs_true_value()]);
        t_true(count($rows) === 0, "the injected self-comparison does not leak rows via Preview::findAll(): {$table->sql}");
    },

    "Preview_Model_Db_Table_Preview::findAll(): an ordinary lookup still works exactly as before" => function () {
        $db = sqlisibs_db();
        $db->query('CREATE TABLE application_option_preview (preview_id INTEGER, option_id INTEGER)');
        $db->query('CREATE TABLE application_option_preview_language (preview_id INTEGER, language_code TEXT, title TEXT, description TEXT, library_id INTEGER)');
        $db->query('INSERT INTO application_option_preview (preview_id, option_id) VALUES (1, 42)');
        $db->query("INSERT INTO application_option_preview_language (preview_id, language_code, title, description, library_id) VALUES (1, 'en', 'top-secret-title', 'desc', 1)");

        $table = new class extends Preview_Model_Db_Table_Preview {
            public function __construct()
            {
            }

            public function fetchAll($select = null, $order = null, $count = null, $offset = null)
            {
                return $this->_db->fetchAll((string) $select);
            }
        };
        sqlisibs_inject_adapter($table, $db);

        $rows = $table->findAll(['option_id' => 42]);
        t_true(count($rows) === 1, 'a normal column lookup is unaffected by the fix');
        t_equal('top-secret-title', $rows[0]['title'], 'the real row comes back');
    },

    // --- 3. Admin_Model_Db_Table_Admin::findAllForBackoffice() ------------------------------

    "Admin_Model_Db_Table_Admin::findAllForBackoffice(): a malicious filter key is defeated, not silently dropped" => function () {
        $db = sqlisibs_db();
        $db->query('CREATE TABLE admin (admin_id INTEGER, role_id INTEGER, parent_id INTEGER, firstname TEXT, lastname TEXT, email TEXT, company TEXT, website TEXT, phone TEXT)');
        $db->query('CREATE TABLE acl_role (role_id INTEGER, code TEXT, label TEXT)');
        $db->query("INSERT INTO acl_role (role_id, code, label) VALUES (1, 'admin', 'Administrator')");
        $db->query("INSERT INTO admin (admin_id, role_id, parent_id, firstname, lastname, email, company, website, phone) VALUES (1, 1, NULL, 'Alice', 'A', 'alice@example.com', '', '', '')");
        $db->query("INSERT INTO admin (admin_id, role_id, parent_id, firstname, lastname, email, company, website, phone) VALUES (2, 1, NULL, 'Bob', 'B', 'secret-admin@example.com', '', '', '')");

        $table = new class extends Admin_Model_Db_Table_Admin {
            public function __construct()
            {
            }

            public function toModelClass($rows)
            {
                return $rows; // skip the real row-class wiring, return the raw rows for the test
            }
        };
        sqlisibs_inject_adapter($table, $db);

        // Before the fix: Zend_Db_Select::_where() only binds $fValue when $fKey contains a "?";
        // with a plain key it used $fKey 100% verbatim as the WHERE clause (no quoting, no " = ?"
        // concatenation at all - unlike the other sites in this file). So the "key" here does not
        // need to break out of anything: the attacker just supplies a complete boolean condition
        // as the key and it runs as-is, silently dropping $fValue entirely.
        // Qualified with "a." (same as the legitimate filter below) so the raw condition is not
        // itself rejected as an ambiguous column reference between the self-joined "a"/"pa" admin
        // tables - that would mask the fix behind an unrelated SQL error either way.
        $maliciousField = 'a.admin_id = 1 OR 1=1';
        $caught = null;
        try {
            $rows = $table->findAllForBackoffice([$maliciousField => 999]);
        } catch (\Throwable $e) {
            $caught = $e;
        }
        // Whichever safe outcome the fix produces (a clean empty result or a query error), the
        // assertion itself must run outside the try: a real leak (t_true below failing) must not
        // be swallowed as if it were an unrelated query error.
        if ($caught !== null) {
            t_true(strpos($caught->getMessage(), 'secret-admin') === false, 'whatever failed, no secret admin data leaked in the error');
        } else {
            t_true(count($rows) === 0, 'the always-true raw condition no longer leaks every admin row');
        }
    },

    "Admin_Model_Db_Table_Admin::findAllForBackoffice(): an ordinary filter still works exactly as before" => function () {
        $db = sqlisibs_db();
        $db->query('CREATE TABLE admin (admin_id INTEGER, role_id INTEGER, parent_id INTEGER, firstname TEXT, lastname TEXT, email TEXT, company TEXT, website TEXT, phone TEXT)');
        $db->query('CREATE TABLE acl_role (role_id INTEGER, code TEXT, label TEXT)');
        $db->query("INSERT INTO acl_role (role_id, code, label) VALUES (1, 'admin', 'Administrator')");
        $db->query("INSERT INTO admin (admin_id, role_id, parent_id, firstname, lastname, email, company, website, phone) VALUES (1, 1, NULL, 'Alice', 'A', 'alice@example.com', '', '', '')");
        $db->query("INSERT INTO admin (admin_id, role_id, parent_id, firstname, lastname, email, company, website, phone) VALUES (2, 1, NULL, 'Bob', 'B', 'secret-admin@example.com', '', '', '')");

        $table = new class extends Admin_Model_Db_Table_Admin {
            public function __construct()
            {
            }

            public function toModelClass($rows)
            {
                return $rows;
            }
        };
        sqlisibs_inject_adapter($table, $db);

        // A plain column-name filter now works correctly (it used to silently do nothing).
        // Qualified with "a." because the query self-joins admin as "pa" (parent), same as any
        // real caller of this method would need to for an unambiguous column.
        $rows = $table->findAllForBackoffice(['a.admin_id' => 1]);
        t_true(count($rows) === 1, 'a normal plain-key filter now actually filters');
        t_equal('alice@example.com', $rows[0]['email'], 'the right admin comes back');

        // The one real caller today (Admin_Backoffice_ListController::findallAction()) passes a
        // raw multi-column LIKE template as the key, with the same value bound to every "?" in it.
        // That path must keep working exactly as before: it is a hardcoded template, not a
        // forwarded request key, so it is intentionally left untouched by this fix.
        $likeFilters = ["(a.email LIKE ? OR a.firstname LIKE ?)" => '%secret-admin%'];
        $likeRows = $table->findAllForBackoffice($likeFilters);
        t_true(count($likeRows) === 1, 'the raw LIKE-template filter path used by the real caller is unaffected');
        t_equal('secret-admin@example.com', $likeRows[0]['email'], 'the LIKE template still matches the right row');
    },

    // --- 4. Catalog_Model_Db_Table_Product_Group_Value / Group_Option_Value::findAll() -----

    "Catalog_Model_Db_Table_Product_Group_Value::findAll(): a malicious array key no longer leaks rows" => function () {
        $db = sqlisibs_db();
        $db->query('CREATE TABLE catalog_product_group (group_id INTEGER, app_id INTEGER, as_checkbox INTEGER)');
        $db->query('CREATE TABLE catalog_product_group_value (value_id INTEGER, group_id INTEGER, secret TEXT)');
        $db->query('INSERT INTO catalog_product_group (group_id, app_id, as_checkbox) VALUES (1, 10, 0)');
        $db->query("INSERT INTO catalog_product_group_value (value_id, group_id, secret) VALUES (1, 1, 'group-secret')");

        $table = new class extends Catalog_Model_Db_Table_Product_Group_Value {
            public $sql;

            public function __construct()
            {
            }

            public function fetchAll($select = null, $order = null, $count = null, $offset = null)
            {
                $this->sql = (string) $select;
                return $this->_db->fetchAll($this->sql);
            }
        };
        sqlisibs_inject_adapter($table, $db);

        $rows = $table->findAll([sqlisibs_malicious('value_id') => sqlisibs_true_value()]);
        t_true(count($rows) === 0, "the injected self-comparison does not leak rows: {$table->sql}");
    },

    "Catalog_Model_Db_Table_Product_Group_Value::findAll(): an ordinary lookup still works exactly as before" => function () {
        $db = sqlisibs_db();
        $db->query('CREATE TABLE catalog_product_group (group_id INTEGER, app_id INTEGER, as_checkbox INTEGER)');
        $db->query('CREATE TABLE catalog_product_group_value (value_id INTEGER, group_id INTEGER, secret TEXT)');
        $db->query('INSERT INTO catalog_product_group (group_id, app_id, as_checkbox) VALUES (1, 10, 0)');
        $db->query("INSERT INTO catalog_product_group_value (value_id, group_id, secret) VALUES (1, 1, 'group-secret')");

        $table = new class extends Catalog_Model_Db_Table_Product_Group_Value {
            public function __construct()
            {
            }

            public function fetchAll($select = null, $order = null, $count = null, $offset = null)
            {
                return $this->_db->fetchAll((string) $select);
            }
        };
        sqlisibs_inject_adapter($table, $db);

        $rows = $table->findAll(['value_id' => 1]);
        t_true(count($rows) === 1, 'a normal column lookup is unaffected by the fix');
        t_equal('group-secret', $rows[0]['secret'], 'the real row comes back');
    },

    "Catalog_Model_Db_Table_Product_Group_Option_Value::findAll(): a malicious array key no longer leaks rows" => function () {
        $db = sqlisibs_db();
        $db->query('CREATE TABLE catalog_product_group_option (option_id INTEGER, group_id INTEGER)');
        $db->query('CREATE TABLE catalog_product_group_option_value (value_id INTEGER, option_id INTEGER, secret TEXT)');
        $db->query('INSERT INTO catalog_product_group_option (option_id, group_id) VALUES (1, 1)');
        $db->query("INSERT INTO catalog_product_group_option_value (value_id, option_id, secret) VALUES (1, 1, 'option-secret')");

        $table = new class extends Catalog_Model_Db_Table_Product_Group_Option_Value {
            public $sql;

            public function __construct()
            {
            }

            public function fetchAll($select = null, $order = null, $count = null, $offset = null)
            {
                $this->sql = (string) $select;
                return $this->_db->fetchAll($this->sql);
            }
        };
        sqlisibs_inject_adapter($table, $db);

        $rows = $table->findAll([sqlisibs_malicious('value_id') => sqlisibs_true_value()]);
        t_true(count($rows) === 0, "the injected self-comparison does not leak rows: {$table->sql}");
    },

    "Catalog_Model_Db_Table_Product_Group_Option_Value::findAll(): an ordinary lookup still works exactly as before" => function () {
        $db = sqlisibs_db();
        $db->query('CREATE TABLE catalog_product_group_option (option_id INTEGER, group_id INTEGER)');
        $db->query('CREATE TABLE catalog_product_group_option_value (value_id INTEGER, option_id INTEGER, secret TEXT)');
        $db->query('INSERT INTO catalog_product_group_option (option_id, group_id) VALUES (1, 1)');
        $db->query("INSERT INTO catalog_product_group_option_value (value_id, option_id, secret) VALUES (1, 1, 'option-secret')");

        $table = new class extends Catalog_Model_Db_Table_Product_Group_Option_Value {
            public function __construct()
            {
            }

            public function fetchAll($select = null, $order = null, $count = null, $offset = null)
            {
                return $this->_db->fetchAll((string) $select);
            }
        };
        sqlisibs_inject_adapter($table, $db);

        $rows = $table->findAll(['value_id' => 1]);
        t_true(count($rows) === 1, 'a normal column lookup is unaffected by the fix');
        t_equal('option-secret', $rows[0]['secret'], 'the real row comes back');
    },

    // --- 5. Application_Model_Db_Table_Option_Value::findAllWithOptionsInfos() -------------

    "Application_Model_Db_Table_Option_Value::findAllWithOptionsInfos(): a malicious array key no longer leaks rows" => function () {
        $db = sqlisibs_db();
        $db->query('CREATE TABLE application_option_value (value_id INTEGER, option_id INTEGER, app_id INTEGER, tabbar_name TEXT, secret TEXT)');
        $db->query('CREATE TABLE application_option (option_id INTEGER, name TEXT)');
        $db->query('INSERT INTO application_option (option_id, name) VALUES (1, "Feature")');
        $db->query("INSERT INTO application_option_value (value_id, option_id, app_id, tabbar_name, secret) VALUES (1, 1, 10, NULL, 'value-secret')");

        $table = new class extends Application_Model_Db_Table_Option_Value {
            public $sql;

            public function __construct()
            {
            }

            public function fetchAll($select = null, $order = null, $count = null, $offset = null)
            {
                $this->sql = (string) $select;
                return $this->_db->fetchAll($this->sql);
            }
        };
        sqlisibs_inject_adapter($table, $db);

        $rows = $table->findAllWithOptionsInfos([sqlisibs_malicious('value_id') => sqlisibs_true_value()]);
        t_true(count($rows) === 0, "the injected self-comparison does not leak rows via findAllWithOptionsInfos(): {$table->sql}");
    },

    "Application_Model_Db_Table_Option_Value::findAllWithOptionsInfos(): an ordinary lookup still works exactly as before" => function () {
        $db = sqlisibs_db();
        $db->query('CREATE TABLE application_option_value (value_id INTEGER, option_id INTEGER, app_id INTEGER, tabbar_name TEXT, secret TEXT)');
        $db->query('CREATE TABLE application_option (option_id INTEGER, name TEXT)');
        $db->query('INSERT INTO application_option (option_id, name) VALUES (1, "Feature")');
        $db->query("INSERT INTO application_option_value (value_id, option_id, app_id, tabbar_name, secret) VALUES (1, 1, 10, NULL, 'value-secret')");

        $table = new class extends Application_Model_Db_Table_Option_Value {
            public function __construct()
            {
            }

            public function fetchAll($select = null, $order = null, $count = null, $offset = null)
            {
                return $this->_db->fetchAll((string) $select);
            }
        };
        sqlisibs_inject_adapter($table, $db);

        $rows = $table->findAllWithOptionsInfos(['value_id' => 1]);
        t_true(count($rows) === 1, 'a normal column lookup is unaffected by the fix');
        t_equal('value-secret', $rows[0]['secret'], 'the real row comes back');
    },

    // --- 6. Core_Model_Default_Abstract::fetchElement() / elementExists() / insertOrUpdate() ---

    'Core_Model_Default_Abstract::fetchElement(): a malicious key can no longer break out of the backtick quoting' => function () {
        $db = sqlisibs_db();
        $table = sqlisibs_accounts_table($db);

        $model = new class($table) extends Core_Model_Default_Abstract {
            private $_injectedTable;

            public function __construct($table)
            {
                $this->_injectedTable = $table;
            }

            public function getTable()
            {
                return $this->_injectedTable;
            }

            public function hasTable()
            {
                return true;
            }
        };

        // Backtick-wrapping only, as fetchElement() used to do, closes early on a key containing a
        // backtick and lets the attacker append a free-form OR: "`id` = 1 OR `id`=`id` = ?" is true
        // for the id=1 row no matter what $value is bound to the trailing "= ?".
        $maliciousField = 'id` = 1 OR `id`=`id';

        $caught = null;
        try {
            $result = $model->fetchElement([$maliciousField => 999]);
        } catch (\Throwable $e) {
            $caught = $e;
        }
        // Same reasoning as the Admin test above: the assertion must run outside the try, so a
        // real leak is never mistaken for (and swallowed as) an unrelated query error.
        if ($caught !== null) {
            t_true(strpos($caught->getMessage(), 'secret') === false, 'whatever failed, no secret value was reflected back in the error');
        } else {
            t_true($result === null || $result === false, 'the backtick-breakout key no longer leaks a row');
        }
    },

    'Core_Model_Default_Abstract::fetchElement(): an ordinary key/value lookup still works exactly as before' => function () {
        $db = sqlisibs_db();
        $table = sqlisibs_accounts_table($db);

        $model = new class($table) extends Core_Model_Default_Abstract {
            private $_injectedTable;

            public function __construct($table)
            {
                $this->_injectedTable = $table;
            }

            public function getTable()
            {
                return $this->_injectedTable;
            }

            public function hasTable()
            {
                return true;
            }
        };

        $result = $model->fetchElement(['email' => 'bob@example.com']);
        t_true(is_array($result), 'a normal key/value lookup is unaffected by the fix');
        t_equal('bob-secret', $result['secret'], 'the real row comes back');

        t_true($model->elementExists(['email' => 'bob@example.com']) === true, 'elementExists() (built on fetchElement()) still works too');
        t_true($model->elementExists(['email' => 'nobody@example.com']) === false, 'elementExists() still returns false for a miss');
    },

];
