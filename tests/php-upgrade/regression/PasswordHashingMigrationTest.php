<?php
/**
 * encrypt_password() (lib/Siberian/Pure.php) was a single global helper, `sha1($password)`, used by all three
 * account types (Admin, Backoffice, Customer) for both setting and verifying passwords. Unsalted sha1 is
 * GPU-crackable at billions of guesses/sec, so a leak of any of those tables turns into near-total plaintext
 * password recovery.
 *
 * The fix adds two global helpers:
 * - hash_password_secure($password): password_hash($password, PASSWORD_DEFAULT) - the new "set password" scheme.
 * - verify_password_secure($password, $storedHash): verifies against either scheme. A stored hash that is exactly
 *   40 lowercase hex characters (the unmistakable shape of the legacy sha1 output) is checked with
 *   hash_equals(sha1($password), $storedHash) (constant-time); anything else goes through password_verify().
 *
 * Each account type's "set password" path (setPassword()/set_password_object()) now calls hash_password_secure().
 * Each account type's "verify login" path (authenticate() -> the private _checkPassword()) now calls
 * verify_password_secure(), and on a successful verify against a legacy-shaped stored hash, immediately re-saves
 * the record with hash_password_secure($password) through the model's own save() (never a raw SQL update), so the
 * account transparently upgrades off sha1 the moment the user logs in correctly. No existing user is locked out:
 * their current password keeps authenticating against their existing sha1 hash for as long as they don't log in,
 * and the very next successful login both succeeds and silently upgrades the stored hash.
 *
 * isSamePassword() (used only to confirm the *old* password before a password change) is also updated to verify
 * against either scheme, so it keeps working once an account has been upgraded - but it deliberately does NOT
 * rehash on its own: the password-change flow that calls it always calls setPassword() with the *new* password
 * right afterwards, which already writes a fresh hash_password_secure() hash.
 *
 * This suite's bootstrap loads Zend and the composer vendor tree only, no database and no full app (see
 * bootstrap.php). Each account type's real, unmodified model class is exercised through a tiny subclass that
 * overrides only the DB-touching leaves (getPassword()/setData()/save()) with an in-memory double, the same
 * pattern HashEqualsComparisonsTest.php uses for Admin_Model_Admin_Abstract/Backoffice_Model_User/Api_Model_User.
 */
if (!class_exists('Core_Model_Default', false)) {
    class Core_Model_Default
    {
        public function __construct($params = [])
        {
        }
    }
}

$siberian = dirname(__DIR__, 3) . '/siberian';
$modules = $siberian . '/app/sae/modules';

require_once $siberian . '/lib/Siberian/Pure.php';
require_once $siberian . '/lib/Siberian/PasswordHashing.php';
require_once $modules . '/Admin/Model/Admin/Abstract.php';
require_once $modules . '/Backoffice/Model/User.php';
require_once $modules . '/Customer/Model/Customer.php';

/** A fixed, otherwise-valid password used throughout; satisfies strong_password() for Admin/Backoffice too. */
const PW_TEST_PASSWORD = 'CorrectHorse1!';
const PW_TEST_WRONG = 'totally-wrong-password';

/**
 * In-memory doubles: one password column, a save() counter, nothing else from the real model touched. Each
 * extends the real, unmodified class under test, so setPassword()/isSamePassword()/authenticate() run the real
 * (now fixed) code.
 */
function pw_test_admin($storedHash)
{
    return new class($storedHash) extends Admin_Model_Admin_Abstract {
        public $saveCalls = 0;
        private $stored;

        public function __construct($stored)
        {
            $this->stored = $stored;
        }

        public function getPassword()
        {
            return $this->stored;
        }

        public function setData($key, $value = null)
        {
            if ($key === 'password') {
                $this->stored = $value;
            }
            return $this;
        }

        public function save()
        {
            $this->saveCalls++;
            return $this;
        }
    };
}

function pw_test_backoffice($storedHash)
{
    return new class($storedHash) extends Backoffice_Model_User {
        public $saveCalls = 0;
        private $stored;

        public function __construct($stored)
        {
            $this->stored = $stored;
        }

        public function getPassword()
        {
            return $this->stored;
        }

        public function setData($key, $value = null)
        {
            if ($key === 'password') {
                $this->stored = $value;
            }
            return $this;
        }

        public function save()
        {
            $this->saveCalls++;
            return $this;
        }
    };
}

function pw_test_customer($storedHash)
{
    return new class($storedHash) extends Customer_Model_Customer {
        public $saveCalls = 0;
        private $stored;

        public function __construct($stored)
        {
            $this->stored = $stored;
        }

        public function getPassword()
        {
            return $this->stored;
        }

        public function setData($key, $value = null)
        {
            if ($key === 'password') {
                $this->stored = $value;
            }
            return $this;
        }

        public function save($sanityCheck = true)
        {
            $this->saveCalls++;
            return $this;
        }
    };
}

/** @return array account-type label => [factory, setPassword callback] */
function pw_test_accounts(): array
{
    return [
        'admin' => [
            'make' => 'pw_test_admin',
            'setPassword' => function ($account, $password) {
                $account->setPassword($password);
            },
        ],
        'backoffice' => [
            'make' => 'pw_test_backoffice',
            'setPassword' => function ($account, $password) {
                $account->setPassword($password);
            },
        ],
        'customer' => [
            'make' => 'pw_test_customer',
            'setPassword' => function ($account, $password) {
                $account->setPassword($password);
            },
        ],
    ];
}

$tests = [];

foreach (pw_test_accounts() as $type => $spec) {
    $make = $spec['make'];
    $setPassword = $spec['setPassword'];
    $legacyHash = sha1(PW_TEST_PASSWORD);

    // (a) + (b): an existing legacy sha1 hash still authenticates (no lockout), and that successful login
    // immediately rehashes the stored value to the password_hash() format, saved through the model's save().
    $tests["$type: a legacy sha1 hash still authenticates and is rehashed on success"] = function () use ($make, $legacyHash) {
        $account = $make($legacyHash);

        t_true($account->authenticate(PW_TEST_PASSWORD), 'the correct password still logs in against the old sha1 hash');
        t_equal(1, $account->saveCalls, 'the rehash was persisted through the model\'s own save()');

        $newHash = $account->getPassword();
        t_true(preg_match('/^[a-f0-9]{40}$/', $newHash) !== 1, 'the stored hash is no longer sha1-shaped');
        t_true(password_verify(PW_TEST_PASSWORD, $newHash), 'the new stored hash verifies as a password_hash() hash');
    };

    // (c): logging in again after the upgrade authenticates on the new hash, and is not mistaken for legacy again.
    $tests["$type: a second login after the upgrade authenticates on the new hash without re-flagging it as legacy"] = function () use ($make, $legacyHash) {
        $account = $make($legacyHash);
        t_true($account->authenticate(PW_TEST_PASSWORD), 'first login upgrades the hash');
        $upgradedHash = $account->getPassword();
        $account->saveCalls = 0;

        t_true($account->authenticate(PW_TEST_PASSWORD), 'second login, now against the upgraded hash');
        t_equal($upgradedHash, $account->getPassword(), 'the stored hash is unchanged by the second login');
        t_equal(0, $account->saveCalls, 'a password_hash()-format hash is never treated as legacy, so no further save');
    };

    // (d): a brand-new password set via the set-password path produces a password_hash() hash from the start.
    $tests["$type: setPassword() produces a password_hash() hash from the start, never legacy sha1"] = function () use ($make, $setPassword) {
        $account = $make(null);
        $setPassword($account, PW_TEST_PASSWORD);

        $hash = $account->getPassword();
        t_true(preg_match('/^[a-f0-9]{40}$/', $hash) !== 1, 'not sha1-shaped');
        t_true(password_verify(PW_TEST_PASSWORD, $hash), 'a password_hash() hash, verifiable with password_verify()');
    };

    // (e): a wrong password is rejected in both the legacy-hash and the new-hash case, and never triggers a save.
    $tests["$type: an incorrect password is rejected against both a legacy hash and an upgraded hash"] = function () use ($make, $legacyHash) {
        $legacyAccount = $make($legacyHash);
        t_true(!$legacyAccount->authenticate(PW_TEST_WRONG), 'rejected against the legacy sha1 hash');
        t_equal(0, $legacyAccount->saveCalls, 'a failed login never rehashes/saves');

        $upgradedAccount = $make(hash_password_secure(PW_TEST_PASSWORD));
        t_true(!$upgradedAccount->authenticate(PW_TEST_WRONG), 'rejected against the upgraded password_hash() hash');
        t_equal(0, $upgradedAccount->saveCalls, 'still no save on a failed login');
    };

    // isSamePassword() (old-password confirmation before a change) must keep working against either stored shape,
    // but deliberately never rehashes on its own - the caller always calls setPassword() with the new password
    // right after a successful confirmation, which already writes a fresh hash.
    $tests["$type: isSamePassword() matches the right password against legacy and upgraded hashes, without rehashing itself"] = function () use ($make, $legacyHash) {
        $legacyAccount = $make($legacyHash);
        t_true($legacyAccount->isSamePassword(PW_TEST_PASSWORD), 'matches against the legacy sha1 hash');
        t_true(!$legacyAccount->isSamePassword(PW_TEST_WRONG), 'a wrong password does not match');
        t_equal(0, $legacyAccount->saveCalls, 'isSamePassword() never saves on its own');

        $upgradedAccount = $make(hash_password_secure(PW_TEST_PASSWORD));
        t_true($upgradedAccount->isSamePassword(PW_TEST_PASSWORD), 'matches against the upgraded hash');
        t_true(!$upgradedAccount->isSamePassword(PW_TEST_WRONG), 'a wrong password does not match the upgraded hash either');
    };
}

$tests['encrypt_password() is left in place, untouched, for anything still referencing it by name'] = function () {
    t_equal(sha1('secret1'), encrypt_password('secret1'));
};

$tests['hash_password_secure() returns a password_hash()-format hash, never the legacy sha1 shape'] = function () {
    $hash = hash_password_secure(PW_TEST_PASSWORD);
    t_true(preg_match('/^[a-f0-9]{40}$/', $hash) !== 1, 'not sha1-shaped');
    t_true(password_verify(PW_TEST_PASSWORD, $hash), 'password_hash() output verifies');
    t_true(hash_password_secure(PW_TEST_PASSWORD) !== $hash, 'password_hash() salts, so two calls differ');
};

$tests['verify_password_secure() is precise about the legacy shape (exactly 40 lowercase hex characters)'] = function () {
    t_true(verify_password_secure('secret1', sha1('secret1')), 'a genuine legacy hash verifies');
    t_true(!verify_password_secure('secret1', strtoupper(sha1('secret1'))), 'uppercase hex is not treated as the legacy shape');
    t_true(!verify_password_secure('secret1', sha1('secret1') . 'a'), '41 characters is not treated as the legacy shape');
    t_true(!verify_password_secure('secret1', substr(sha1('secret1'), 0, 39)), '39 characters is not treated as the legacy shape');
};

$tests['set_password_object() (shared by Admin and Backoffice setPassword()) now writes a password_hash() hash'] = function () {
    $target = new class {
        public $data = [];

        public function setData($key, $value)
        {
            $this->data[$key] = $value;
            return $this;
        }
    };

    set_password_object($target, PW_TEST_PASSWORD);

    t_true(preg_match('/^[a-f0-9]{40}$/', $target->data['password']) !== 1, 'not sha1-shaped');
    t_true(password_verify(PW_TEST_PASSWORD, $target->data['password']), 'password_hash() format');
};

return $tests;
