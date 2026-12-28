<?php

/**
 * Class Backoffice_Model_User
 */
class Backoffice_Model_User extends Core_Model_Default
{
    /**
     * Backoffice_Model_User constructor.
     * @param array $datas
     */
    public function __construct($datas = [])
    {
        parent::__construct($datas);
        $this->_db_table = 'Backoffice_Model_Db_Table_User';
    }

    /**
     * @param $password
     * @param int $min_length
     * @return $this
     * @throws Zend_Exception
     */
    public function setPassword($password, $min_length = 9)
    {
        return set_password_object($this, $password, $min_length);
    }

    /**
     * @param $password
     * @return bool
     */
    public function isSamePassword($password)
    {
        return verify_password_secure((string) $password, (string) $this->getPassword());
    }

    /**
     * @param $password
     * @return bool
     */
    public function authenticate($password)
    {
        return $this->_checkPassword($password);
    }

    /**
     * @param $password
     * @return string
     */
    private function _encrypt($password)
    {
        return sha1($password);
    }

    /**
     * @param $password
     * @return bool
     */
    private function _checkPassword($password)
    {
        $storedHash = (string) $this->getPassword();

        if (!verify_password_secure((string) $password, $storedHash)) {
            return false;
        }

        if (preg_match('/^[a-f0-9]{40}$/', $storedHash) === 1) {
            $this->_rehashIfLegacy($password);
        }

        return true;
    }

    /**
     * Legacy sha1 hashes (encrypt_password()) are rehashed to hash_password_secure() the moment they are confirmed
     * correct, so a backoffice user stays logged in indefinitely on their existing password while the stored hash
     * transparently upgrades off sha1 on their next successful login. Never done from a raw SQL update: it goes
     * through the model's own save() so timestamps/validation/events still run.
     *
     * @param string $password
     */
    private function _rehashIfLegacy($password)
    {
        try {
            $this->setData('password', hash_password_secure($password));
            $this->save();
        } catch (\Throwable $e) {
            // Best-effort upgrade: a failure here must never turn an already-successful login into a failed one.
        }
    }

}