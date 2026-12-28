<?php

class Acl_Model_Acl extends Core_Model_Default
{

    /**
     * Admin's rôle
     *
     * @type string
     */
    private $__role;

    private $__role_obj;

    /**
     * ACL
     *
     * @type Zend_Acl
     */
    protected $__acl;

    /**
     * Available Resources
     *
     * @type array
     */
    private $__resources = [];

    /**
     * Resources Labels
     *
     * @type array
     */
    private $__resource_labels = [];

    /**
     * Link between URLs & Resources
     *
     * @type array
     */
    private $__urls = [];

    /**
     * @param $admin
     * @return $this
     * @throws Zend_Exception
     */
    public function prepare($admin): self
    {
        $roleId = $admin->getRoleId();
        $this->__role_obj = (new Acl_Model_Role())->getRoleById($roleId);

        $this->__role = $this->__role_obj->getCode();
        $this->__build();

        return $this;
    }

    /**
     * @return Zend_Acl
     */
    public function getAcl()
    {
        return $this->__acl;
    }

    /**
     * Test if the user can access a given resource
     *
     * @params $resource string
     * @return bool
     */
    public function isAllowed($resource, $value_id = null)
    {

        if (is_array($resource)) {
            $resources = [
                // sprintf("%s/*", $resource["module"]),
                sprintf("%s/%s/*", $resource["module"], $resource["controller"]),
                sprintf("%s/%s/%s", $resource["module"], $resource["controller"], $resource["action"]),
            ];

            // `cms/application_page/{editpost,addblock}` is a save endpoint shared by
            // several features, not just "Custom Page" (the only one whose ACL resource
            // is actually wired to `cms/application_page/*`): e.g. "Places" reuses this
            // very same controller/template to save its own content
            // (Places_ApplicationController::loadformAction() renders
            // `cms/application/page/edit.phtml`, whose form posts back here), and other
            // features/modules are known to depend on it the same way. A role without
            // "Custom Page" access but with the other feature's access would therefore be
            // wrongly denied here under a plain role-ACL check. Resolve the feature that
            // actually owns the $value_id being edited instead, and defer to that
            // feature's own ACL resource ("feature_<code>", same convention as
            // Application_Model_Application_Abstract::isFeatureAllowed()) rather than
            // unconditionally allowing *every* role regardless of permissions, which is
            // what the previous "//TEMP" bypass did for nearly a decade.
            if (in_array("cms/application_page/editpost", $resources, true)
                || in_array("cms/application_page/addblock", $resources, true)
            ) {
                $owningFeatureCode = null;

                if (!empty($value_id)) {
                    $optionValue = new Application_Model_Option_Value();
                    $optionValue->find($value_id);

                    if ($optionValue->getId() && $optionValue->getOptionId()) {
                        $owningOption = new Application_Model_Option();
                        $owningOption->find($optionValue->getOptionId());

                        if ($owningOption->getId()) {
                            $owningFeatureCode = $owningOption->getCode();
                        }
                    }
                }

                // No resolvable owning feature: fail closed instead of allowing everyone.
                return $owningFeatureCode !== null
                    ? $this->isAllowed('feature_' . $owningFeatureCode)
                    : false;
            }

            $resource = null;
        } else {
            $resources = [$resource];
        }

        foreach ($resources as $res) {
            if (isset($this->__urls[$res])) {
                $resource = $this->__urls[$res];
                break;
            }
        }

        if (!empty($resource) AND !in_array($resource, $this->__acl->getResources())) {
            return true;
        }

        return is_null($resource) ? true : $this->__acl->isAllowed($this->__role, $resource, $value_id);
    }

    /**
     * Deny some extra resources
     *
     * @params $resources array
     * @return bool
     */
    public function denyResources($resources, $add_privileges = false)
    {
        $acl = $this->__acl;
        $resource_obj = new Acl_Model_Resource();
        $urls = $resource_obj->getUrls($resources);
        $this->__urls = array_merge($this->__urls, $urls);

        foreach ($resources as $key => $code) {
            $acl->deny($this->__role, $code, $add_privileges ? $key : null);
        }

        return $this;
    }

    /**
     * Build the ACLs
     *
     * @return Acl_Model_Acl
     */
    private function __build()
    {

        $this->__acl = new Zend_Acl();

        $role = new Zend_Acl_Role($this->__role);

        $this->__buildResources();

        $this->__acl->addRole($role);
        $this->__acl->allow($role);

        $resource = new Acl_Model_Resource();
        $denied_resources = $resource->getDeniedResources($this->__role_obj->getRoleId());

        if (!empty($denied_resources)) {
            $this->__acl->deny($role, $denied_resources, null);
        }

        return $this;

    }

    /**
     * Build the resources, updates the labels and the URLs
     *
     * @return array
     */
    private function __buildResources()
    {

        if (empty($this->__resources)) {

            $resource = new Acl_Model_Resource();
            $this->__resources = $resource->getResources();

            $inserted_resources = [];

            foreach ($this->__resources as $resource) {

                if (!in_array($resource, $inserted_resources)) {
                    $inserted_resources[] = $resource;
                    $this->__acl->addResource(new Zend_Acl_Resource($resource));
                } else {
                    # try to fix the duplicate
                    $resource_model = new Acl_Model_Resource();
                    $resource_model->find($resource, "code");
                    $resource_model->delete();
                }
            }

            $resource = new Acl_Model_Resource();
            $this->__urls = $resource->getUrls($this->__resources);
        }

        return $this->__resources;

    }
}
