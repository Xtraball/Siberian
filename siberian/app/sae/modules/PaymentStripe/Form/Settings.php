<?php

namespace PaymentStripe\Form;

use Siberian_Form_Abstract as FormAbstract;

/**
 * Class Settings
 * @package PaymentStripe\Form
 */
class Settings extends FormAbstract
{
    /**
     * @throws \Zend_Form_Exception
     */
    public function init()
    {
        parent::init();

        $this
            ->setAction(__path('/paymentstripe/settings/save'))
            ->setAttrib('id', 'form-payment-stripe');

        // Bind as a create form!
        self::addClass('create', $this);

        // Builds the default form from schema!
        $this->addSimpleHidden('value_id');
        $gateway = $this->addSimpleHidden('gateway');
        $gateway->setValue('stripe');

        // CSRF token: without it, a plain cross-site auto-submitting form could silently repoint this app's
        // Stripe keys to an attacker's account. The FormElements/Form decorators set in
        // Siberian_Form_Abstract::init() render every element generically, and the index template echoes this
        // form object directly ("echo $formStripe"), so the hidden token input appears on the real page with no
        // template change, and gets posted back like any other field for isValid() below to check.
        $this->addElement(new \Zend_Form_Element_Hash('csrf_token')); // ZF1-OK: Zend's own CSRF element, no Siberian_ replacement yet (docs/decisions/0001-remove-zf1.md)

        $this->addSimpleCheckbox('is_enabled',
            p__('payment_stripe', 'Enabled?'));

        $publicKey = $this->addSimpleText('publishable_key',
            p__('payment_stripe', 'Publishable key'));
        $secretKey = $this->addSimpleText('secret_key',
            p__('payment_stripe', 'Secret key'));

        $publicKey->setRequired(true);
        $secretKey->setRequired(true);

        $save = $this->addSubmit(
            p__('payment_stripe', 'Save'),
            p__('payment_stripe', 'Save'));
        $save->addClass('pull-right');
    }
}
