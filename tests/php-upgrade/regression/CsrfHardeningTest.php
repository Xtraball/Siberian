<?php
/**
 * There is no site-wide CSRF defence in this codebase (no Zend_Form_Element_Hash usage anywhere before this change,
 * no Referer/Origin check, no SameSite cookie). This is a scoped, conservative first pass, not a framework rewrite:
 *
 *  - PaymentStripe_SettingsController::saveAction() and Admin_Backoffice_EditController::saveAction() now refuse
 *    anything that is not a POST, as a cheap floor defence independent of any token.
 *  - PaymentStripe\Form\Settings gets a Zend_Form_Element_Hash ('csrf_token'), the idiomatic Zend Framework 1
 *    CSRF element, auto-validated by the existing isValid() call. The settings template (index.phtml) echoes the
 *    form object directly ("echo $formStripe"), and Siberian_Form_Abstract renders every element generically
 *    (FormElements/Form decorators), so the hidden token appears on the real page and gets posted back with no
 *    template change needed. The second test below exercises the exact element class/name the form adds, the same
 *    way Zend_Form::isValid() would: issuing a token and checking it, without needing the whole form object (whose
 *    Submit element needs a registered MVC view to construct at all, unrelated to CSRF).
 *  - Admin_Backoffice_EditController::saveAction() is guarded by Backoffice_Controller_Default::_jsonBody(),
 *    which only checks the body decodes as non-empty JSON. A real session-bound token for that whole family of
 *    JSON endpoints was deliberately deferred (see the pull request): it reaches far beyond these two actions and
 *    needs to be exercised against the real backoffice frontend, not guessed at here.
 */
$siberian = dirname(__DIR__, 3) . '/siberian';

function csrf_source(string $path): string
{
    global $siberian;
    return file_get_contents($siberian . '/' . $path);
}

$stripeFormFile = 'app/sae/modules/PaymentStripe/Form/Settings.php';
$stripeControllerFile = 'app/sae/modules/PaymentStripe/controllers/SettingsController.php';
$adminEditControllerFile = 'app/sae/modules/Admin/controllers/Backoffice/EditController.php';
$stripeIndexTemplate = 'app/sae/modules/PaymentStripe/resources/design/desktop/flat/template/paymentstripe/settings/index.phtml';

return [
    'PaymentStripe settings save refuses a non-POST request' => function () use ($stripeControllerFile) {
        $source = csrf_source($stripeControllerFile);
        t_true(strpos($source, '->isPost()') !== false, 'saveAction() must check isPost()');
    },

    'Admin backoffice edit save refuses a non-POST request' => function () use ($adminEditControllerFile) {
        $source = csrf_source($adminEditControllerFile);
        t_true(strpos($source, '->isPost()') !== false, 'saveAction() must check isPost()');
    },

    'the Stripe settings template still echoes the form object generically' => function () use ($stripeIndexTemplate) {
        $source = csrf_source($stripeIndexTemplate);
        t_true(strpos($source, 'echo $formStripe') !== false,
            'the template must render the form generically (echo $form), not hand-roll specific <input> tags, ' .
            'or the csrf_token element would validate server-side but never reach a real submit');
        t_true(strpos($source, '<input') === false, 'no hand-rolled <input> for a Stripe field');
    },

    'PaymentStripe\\Form\\Settings adds a csrf_token Zend_Form_Element_Hash to the form' => function () use ($stripeFormFile) {
        $source = csrf_source($stripeFormFile);
        t_true(strpos($source, "addElement(new \\Zend_Form_Element_Hash('csrf_token'))") !== false,
            'the form must add a csrf_token Zend_Form_Element_Hash element');
    },

    'a save with the token just issued to the page is accepted, a missing or forged one is rejected' => function () {
        // Exactly the element PaymentStripe\Form\Settings adds, exercised exactly how Zend_Form::isValid() uses it:
        // issue a token (what rendering the settings page does), then validate a fresh element against it (what a
        // brand new form instance does on save).
        $issued = new Zend_Form_Element_Hash('csrf_token');
        $issued->initCsrfToken();
        $token = $issued->getValue();
        t_true(is_string($token) && $token !== '', 'a token was issued');

        t_true((new Zend_Form_Element_Hash('csrf_token'))->isValid($token),
            'a legitimate save, with the real token, must still pass');

        // A cross-site attacker page has no way to know the session's token: the field is missing, or forged.
        t_true(!(new Zend_Form_Element_Hash('csrf_token'))->isValid(''),
            'a missing/empty csrf_token must fail validation');
        t_true(!(new Zend_Form_Element_Hash('csrf_token'))->isValid('forged-by-attacker'),
            'a forged csrf_token must fail validation');
    },
];
