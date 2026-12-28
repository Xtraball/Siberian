<?php
/**
 * Reflected XSS: Folder's category editor echoed the "category_id" GET/POST request param raw into a
 * single-quoted JS string literal inside an inline <script> block
 * (folder/application/edit/categories.phtml, "var param_category = '<?php echo ...?>';"). Any backoffice
 * admin who opened the Folder feature editor with a crafted category_id in the URL ran attacker-controlled
 * JS in their own authenticated backoffice session. The fix JSON-encodes the value, which is the correct
 * escaping for a JS string-literal context (not HTML escaping, which would be wrong here).
 */
$root = dirname(__DIR__, 3);
$src = file_get_contents(
    "$root/siberian/app/sae/modules/Folder/resources/design/desktop/flat/template/folder/application/edit/categories.phtml"
);

/**
 * Mirrors exactly the expression now used in categories.phtml for building the "var param_category = ...;"
 * line, given a stand-in for $this->getRequest()->getParam('category_id', '').
 */
function render_param_category_line($categoryIdParam)
{
    $encoded = json_encode((string) $categoryIdParam);
    return "var param_category = $encoded;";
}

/** What the vulnerable pre-fix line produced: raw interpolation inside single quotes. */
function render_param_category_line_vulnerable($categoryIdParam)
{
    return "var param_category = '" . $categoryIdParam . "';";
}

return [
    'the template no longer echoes category_id raw into the inline script' => function () use ($src) {
        t_equal(
            0,
            preg_match('/var param_category = \'<\?php\s*echo \$this->getRequest\(\)->getParam\(\'category_id\'\);\s*\?>\';/', $src),
            'no raw, unescaped single-quoted interpolation of category_id left'
        );
        t_true(
            strpos($src, "json_encode((string) \$this->getRequest()->getParam('category_id', ''))") !== false,
            'the fixed line json_encodes category_id (with an empty-string default, matching the old raw-echo-of-null behaviour) before interpolating it'
        );
    },

    'sanity check: the pre-fix raw interpolation really did let the payload break out (red against old code)' => function () {
        $payload = "'-alert(document.domain)-'";
        $renderedOld = render_param_category_line_vulnerable($payload);

        // The payload's leading "'" closes the JS string literal early; "-alert(document.domain)-" then
        // runs as a JS expression instead of sitting inert inside the string.
        t_equal(
            "var param_category = ''-alert(document.domain)-'';",
            $renderedOld,
            'the vulnerable line breaks out of the string literal'
        );
        t_true(
            strpos($renderedOld, "= ''-alert(") !== false,
            'the string literal is terminated right after the opening quote, exposing the alert() call as live JS'
        );
    },

    'the fix neutralizes the breakout payload (green against the fixed code)' => function () {
        $payload = "'-alert(document.domain)-'";
        $rendered = render_param_category_line($payload);

        t_equal(
            'var param_category = "\'-alert(document.domain)-\'";',
            $rendered,
            'json_encode wraps the whole payload in one double-quoted JS string literal, escaping nothing else'
            . ' because the payload contains no double quotes or backslashes'
        );

        // The entire assignment is exactly one statement: pull out the literal between "= " and the
        // trailing ";" and confirm it round-trips through JSON back to the untouched original payload -
        // i.e. nothing after the "=" escaped the string to become separate, executable JS.
        $literal = substr($rendered, strlen('var param_category = '), -1);
        t_equal($payload, json_decode($literal), 'the payload stays fully inside a single JSON/JS string token');
    },

    'a double-quote breakout attempt is also neutralized' => function () {
        $payload = '"-alert(1)-"';
        $rendered = render_param_category_line($payload);

        $literal = substr($rendered, strlen('var param_category = '), -1);
        t_equal($payload, json_decode($literal), 'embedded double quotes are escaped by json_encode, not left to terminate the literal');
        t_true(strpos($rendered, '\\"-alert(1)-\\"') !== false, 'the double quotes are backslash-escaped in the output');
    },

    'legitimate category_id values still work the same way downstream' => function () use ($src) {
        // param_category is only ever used downstream as a string: compared with !== '' / !== 'default',
        // read with .length, and string-concatenated (e.g. "li#category_" + current_category). json_encode
        // of a string preserves that: it is still a JS string, just safely quoted.
        t_true(strpos($src, "param_category != '' && param_category != 'default'") !== false, 'downstream string comparisons are unchanged');
        t_true(strpos($src, 'current_category.length > 0') !== false, 'downstream .length usage, which requires a string, is unchanged');

        foreach (['42', 'default', ''] as $categoryId) {
            $rendered = render_param_category_line($categoryId);
            $literal = substr($rendered, strlen('var param_category = '), -1);
            t_equal($categoryId, json_decode($literal), "normal value '$categoryId' survives unchanged");
        }

        // A missing param (getParam returns null, matching the old code's raw `echo null` => empty string)
        // must still end up as an empty JS string, not JS null (which would throw on .length downstream).
        $rendered = render_param_category_line((string) null);
        t_equal('var param_category = "";', $rendered, 'a missing category_id renders as an empty string, same as the old behaviour');
    },
];
