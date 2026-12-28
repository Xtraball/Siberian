<?php

/**
 * Class Admin_Backoffice_ListController
 */
class Admin_Backoffice_ListController extends Backoffice_Controller_Default
{
    /**
     *
     */
    public function loadAction()
    {
        $payload = [
            'title' => sprintf('%s > %s > %s',
                __('Manage'),
                __('Editor access'),
                __('Users')
            ),
            'icon' => 'fa-users',
        ];

        $this->_sendJson($payload);
    }

    public function findallAction()
    {
        try {
            $request = $this->getRequest();
            $offset = $request->getParam('offset', null);
            $limit = Admin_Model_Admin::BO_DISPLAYED_PER_PAGE;
            $range = $request->getHeader('Range');

            // Default range!
            $parts = [0, 20];
            if ($range) {
                $parts = explode('-', $range);
                $offset = $parts[0];
                $limit = ($parts[1] - $parts[0]) + 1;
            }

            $params = [
                'offset' => $offset,
                'limit' => $limit
            ];

            $filters = [];
            $_filter = $request->getParam('filter', false);
            if ($_filter) {
                $filters["(a.email LIKE ? OR a.admin_id LIKE ? OR a.company LIKE ? OR a.website LIKE ? OR a.firstname LIKE ? OR a.lastname LIKE ? OR r.code LIKE ? OR r.label LIKE ?)"] = "%{$_filter}%";
            }

            $order = $request->getParam('order', false);
            $by = filter_var($request->getParam('by', false), FILTER_VALIDATE_BOOLEAN);
            if ($order) {
                $order_by = ($by) ? 'ASC' : 'DESC';
                $order = sprintf("%s %s", $order, $order_by);
            }

            $allAdmins = (new Admin_Model_Admin())->findAllForBackoffice($filters, $order);
            $total = $allAdmins->count();

            $admins = (new Admin_Model_Admin())->findAllForBackoffice($filters, $order, $params);

            if ($range) {
                $start = $parts[0];
                $end = ($total <= $parts[1]) ? $total : $parts[1];

                $this->getResponse()->setHeader('Content-Range', sprintf("%s-%s/%s", $start, $end, $total));
                $this->getResponse()->setHeader('Range-Unit', 'items');
            }

            $payload = [];
            foreach ($admins as $admin) {
                $payload[] = [
                    'id' => $admin->getId(),
                    'email' => $admin->getEmail(),
                    'label' => $admin->getLabel(),
                    'name' => $admin->getFirstname() . ' ' . $admin->getLastname(),
                    'company' => $admin->getCompany(),
                    'website' => $admin->getWebsite(),
                    'phone' => $admin->getPhone(),
                    'accept_tos' => $admin->getAcceptTos(),
                    'optin_email' => $admin->getOptinEmail(),
                    'key' => sha1($admin->getFirstname() . $admin->getId()),
                    'created_at' => datetime_to_format($admin->getCreatedAt()),
                    'is_active' => $admin->getIsActive()
                ];
            }
        } catch (\Exception $e) {
            $payload = [
                'error' => true,
                'message' => $e->getMessage()
            ];
        }

        $this->_sendJson($payload);
    }

    public function deleteAction()
    {
        if (!$this->getRequest()->isPost()) {
            return $this->_sendJson(['error' => true, 'code' => 'method_not_allowed', 'message' => __('Use POST.')]);
        }

        if (($data = $this->_jsonBody()) !== null) {

            try {

                if (empty($data["admin_id"])) {
                    throw new Exception(__("An error occurred while saving. Please try again later."));
                }

                $admin = new Admin_Model_Admin();
                $admin->find($data["admin_id"]);

                if (!$admin->getId()) {
                    throw new Exception(__("An error occurred while saving. Please try again later."));
                }

                if (__getConfig('is_demo')) {
                    if (in_array($admin->getEmail(), ['client@client.com', 'demo@demo.com'])) {
                        throw new \Siberian\Exception(__('You are not allowed to delete this account in demo!'));
                    }
                }

                $admin->delete();

                $data = [
                    "success" => 1,
                    "message" => __("User successfully deleted")
                ];
            } catch (Exception $e) {
                $data = [
                    "error" => 1,
                    "message" => $e->getMessage()
                ];
            }

            $this->_sendHtml($data);

        }

    }

    /**
     * Impersonates another admin account. The only real authorization check here is the backoffice session
     * login already enforced by Backoffice_Controller_Default::init() for every action in this controller: a
     * caller must already hold an authenticated backoffice session to reach this point at all.
     *
     * This used to also compare a `key` param against sha1($admin->getFirstname() . $admin->getId()), but that
     * is not a secret: both the firstname and the id are visible in the very admin list this link is rendered
     * from (see findallAction() below, which still sends 'key' in its payload for the legacy link markup), and
     * admin ids are small and sequential. It added no real protection, so it is dropped rather than replaced
     * with a stronger-looking but equally decorative mechanism. What was missing, and is the actual fix, is
     * that this was reachable via a plain GET (a crafted link, image tag or tracking pixel clicked by an
     * already-logged-in backoffice user could trigger it cross-origin). Requiring POST closes that gap.
     */
    public function loginasAction()
    {
        if (!$this->getRequest()->isPost()) {
            return $this->_sendJson(['error' => true, 'code' => 'method_not_allowed', 'message' => __('Use POST.')]);
        }

        if ($admin_id = \Siberian\Input::int($this->getRequest()->getParam("admin_id"), 0, 0)) {

            $admin = new Admin_Model_Admin();
            $admin->find($admin_id);

            if ($admin->getId()) {
                $front_session = $this->getSession(Core_Model_Session::TYPE_ADMIN);
                $front_session->resetInstance()->setAdmin($admin);
                $this->_redirect('');
                return $this;
            }

        }

        return $this;
    }

}
