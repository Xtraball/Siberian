<?php
/**
 * Password hashing: the current scheme and verification against either scheme.
 *
 * lib/Siberian/Pure.php's encrypt_password() was, and still is, a single global helper (sha1($password)) used by
 * every account type (Admin, Backoffice, Customer) to both set and verify passwords. Unsalted sha1 is
 * GPU-crackable at billions of guesses/sec, so a leak of any one of those tables turns into near-total plaintext
 * password recovery. encrypt_password() itself is left untouched in Pure.php (other code or stored data may still
 * reference it by name); this file is the new scheme, kept separate so Pure.php - already at its line-count cap
 * (tests/php-upgrade/size-limits.txt, AGENTS.md rule 10: the biggest files never grow, new behaviour goes in a new
 * file/class) - does not have to grow to carry it.
 *
 * Loaded wherever Pure.php is loaded (see app/Bootstrap.php, app/BootstrapCron.php): both are plain global
 * functions, like the rest of Pure.php, so every model can call them unqualified.
 */

/**
 * Current password hashing scheme (salted, adaptive cost): use this for every new or changed password.
 * Replaces encrypt_password()/sha1() as the "set password" scheme for Admin, Backoffice and Customer accounts.
 *
 * @param string $password
 * @return string
 */
function hash_password_secure(string $password): string
{
    return password_hash($password, PASSWORD_DEFAULT);
}

/**
 * Verifies a password against a stored hash in either scheme: the legacy unsalted sha1 (exactly 40 lowercase hex
 * characters, the unmistakable shape of encrypt_password()'s output) or the current password_hash() format.
 * Constant-time in both branches (hash_equals()/password_verify()) so a correct guess cannot be timed out of a
 * partial match. Callers that verify a login should, on a true result where $storedHash was the legacy shape,
 * re-save the record with hash_password_secure($password) so the account transparently upgrades off sha1.
 *
 * @param string $password
 * @param string $storedHash
 * @return bool
 */
function verify_password_secure(string $password, string $storedHash): bool
{
    if (preg_match('/^[a-f0-9]{40}$/', $storedHash) === 1) {
        return hash_equals(sha1($password), $storedHash);
    }

    return password_verify($password, $storedHash);
}
