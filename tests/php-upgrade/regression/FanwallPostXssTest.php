<?php
/**
 * Stored XSS: an unauthenticated visitor can register a customer account with firstname/lastname set to something
 * like "<script>...</script>" (customer registration mass-assigns the raw POST body into the model, bypassing its
 * sanitizing setters). Fanwall\Model\Db\Table\Post::findAllWithCustomer() (and
 * Fanwall\Model\Db\Table\Approval::findAllWithPost()) hydrate posts/approvals through a raw SQL join on the customer
 * table, pulling firstname/lastname directly rather than through Customer_Model_Customer's sanitizing getters. The
 * "Manage posts" and "Publications awaiting approval" moderation tabs then echoed that name unescaped, so the
 * payload executed in the backoffice admin's session the moment they opened the tab.
 */
$root = dirname(__DIR__, 3);
$postSrc = file_get_contents(
    "$root/siberian/app/sae/modules/Fanwall/resources/design/desktop/flat/template/fanwall/application/tab/post.phtml"
);
$approvalSrc = file_get_contents(
    "$root/siberian/app/sae/modules/Fanwall/resources/design/desktop/flat/template/fanwall/application/tab/approval.phtml"
);

return [
    'the post moderation tab escapes the joined customer name' => function () use ($postSrc) {
        t_true(
            strpos($postSrc, 'htmlspecialchars($post->getFirstname() . " " . $post->getLastname(), ENT_QUOTES, \'UTF-8\')') !== false,
            'htmlspecialchars wraps the firstname/lastname concatenation'
        );
        t_equal(
            0,
            preg_match('/<\?php echo \$post->getFirstname\(\) \. " " \. \$post->getLastname\(\);/', $postSrc),
            'no raw, unescaped echo of the name left'
        );
    },

    'the approval moderation tab escapes the joined customer name' => function () use ($approvalSrc) {
        t_true(
            strpos($approvalSrc, 'htmlspecialchars($approval->getFirstname() . " " . $approval->getLastname(), ENT_QUOTES, \'UTF-8\')') !== false,
            'htmlspecialchars wraps the firstname/lastname concatenation'
        );
        t_equal(
            0,
            preg_match('/<\?php echo \$approval->getFirstname\(\) \. " " \. \$approval->getLastname\(\);/', $approvalSrc),
            'no raw, unescaped echo of the name left'
        );
    },

    'the escaping neutralizes a script payload the way the fixed line renders it' => function () {
        // Exactly the expression now used in post.phtml / approval.phtml, against a stand-in for the row the raw
        // SQL join would hand back (customer registration never sanitized these two fields).
        $post = new class {
            public function getFirstname()
            {
                return '<script>alert(document.cookie)</script>';
            }

            public function getLastname()
            {
                return 'Doe';
            }
        };

        $rendered = htmlspecialchars($post->getFirstname() . " " . $post->getLastname(), ENT_QUOTES, 'UTF-8');

        t_true(strpos($rendered, '<script>') === false, 'the raw opening tag does not survive');
        t_true(strpos($rendered, '&lt;script&gt;') !== false, 'the tag is html-entity escaped');
        t_true(strpos($rendered, '&lt;/script&gt;') !== false, 'the closing tag is html-entity escaped');
        t_equal(
            '&lt;script&gt;alert(document.cookie)&lt;/script&gt; Doe',
            $rendered,
            'exact escaped output'
        );
    },
];
