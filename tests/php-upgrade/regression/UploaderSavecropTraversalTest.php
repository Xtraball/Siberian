<?php
/**
 * Core_Model_Lib_Uploader::savecrop() used `file`, `dest_folder` and `new_name` from the request
 * straight in path concatenation: `$temp . $params['file']` to read the source, and
 * `$params['dest_folder'] . $params['new_name']` to write the crop -- independently of each
 * other, with no basename() and no containment check on either side. CropController::validateAction()
 * (and ~14 other controllers across Cms, Application, Catalog, Event, Media, Folder, Mcommerce,
 * Topic, Comment) call savecrop() with `$this->getRequest()->getPost()` passed straight through,
 * reachable by any logged-in app-builder/editor account (Admin_Controller_Default), not only a
 * superadmin. A "../"-laden `file` could read outside the temp directory; a "../"-laden
 * `dest_folder` and/or `new_name` could write outside it, even past an attacker-chosen
 * `dest_folder`, independently of each other.
 *
 * The fix: `file` and `new_name` are reduced to their basename (via the new
 * \Siberian\SafePath::baseName(), which treats a bare ".."/"." the same as basename() does NOT --
 * basename('..') returns '..' unchanged) before being concatenated onto a known-safe directory.
 * `dest_folder` is resolved with the new \Siberian\SafePath::dir(), which collapses "." and ".."
 * lexically (the candidate directory may not exist yet) and checks the result against the real
 * path of the only two places a crop legitimately lands: the temp directory, and the images tree
 * (Application_Model_Application::getBaseImagePath() and friends, all under "/images").
 */

if (!function_exists('__')) {
    function __($text)
    {
        return $text;
    }
}

$siberian = dirname(__DIR__, 3) . '/siberian';
require_once $siberian . '/lib/Siberian/SafePath.php';
require_once $siberian . '/app/sae/modules/Core/Model/Directory.php';

// Core_Model_Lib_Uploader extends the legacy "Core_Model_Default" name, which production wires up
// as an alias to \Core\Model\Base via Siberian\Stubs::loadAliases(); this suite's bootstrap
// doesn't run the whole app, so the two aliases this file actually needs (Core_Model_Default,
// Siberian_Media, both used by Uploader::savecrop()) are set up directly, the same lightweight way
// tests/php-upgrade/db/bootstrap.php already does for Core_Model_Default.
require_once $siberian . '/app/sae/modules/Core/Model/Default/Abstract.php';
require_once $siberian . '/app/sae/modules/Core/Model/Base.php';
require_once $siberian . '/lib/Siberian/Media.php';
if (!class_exists('Core_Model_Default', false)) {
    class_alias(\Core\Model\Base::class, 'Core_Model_Default');
}
if (!class_exists('Siberian_Media', false)) {
    class_alias(\Siberian\Media::class, 'Siberian_Media');
}

// The Core_Model_Default_Abstract constructor reads the logger from the registry regardless of
// what the model needs (same as DefaultAbstractGetTableTest.php).
if (!Zend_Registry::isRegistered('logger')) {
    Zend_Registry::set('logger', new class {
        public function __call($name, $args)
        {
            return null;
        }
    });
}

require_once $siberian . '/app/sae/modules/Core/Model/Lib/Uploader.php';

// Siberian_Media::optimize() (called at the end of a successful savecrop()) starts with a
// Zend_Registry lookup that is normally populated by the full app bootstrap; this suite doesn't
// run that, so disable_media short-circuits it before it reaches anything DB-backed.
\Zend_Registry::set('_config', ['disable_media' => true]);

/**
 * A scratch install root: var/tmp exists (as the real app bootstrap would have made it), images/
 * does not yet (a fresh install before any crop has ever landed there), matching savecrop()'s own
 * "if (!is_dir($folder)) mkdir($folder, 0777, true)" expectation that it may have to create it.
 */
function t_savecrop_fixture()
{
    $base = sys_get_temp_dir() . '/sib-savecrop-' . getmypid() . '-' . bin2hex(random_bytes(4));
    mkdir($base . '/var/tmp', 0777, true);
    Core_Model_Directory::setBasePath($base);

    return $base;
}

function t_savecrop_png($path, $r, $g, $b)
{
    $img = imagecreatetruecolor(20, 20);
    imagefill($img, 0, 0, imagecolorallocate($img, $r, $g, $b));
    imagepng($img, $path);
    imagedestroy($img);
}

function t_savecrop_pixel($path)
{
    $img = imagecreatefrompng($path);
    $rgb = imagecolorat($img, 0, 0);
    $colors = imagecolorsforindex($img, $rgb);
    imagedestroy($img);

    return $colors;
}

function t_savecrop_params(array $overrides = [])
{
    return array_merge([
        'file' => 'src.png',
        'source_width' => 20,
        'source_height' => 20,
        'crop_width' => 20,
        'crop_height' => 20,
        'output_width' => 10,
        'output_height' => 10,
        'x1' => 0,
        'y1' => 0,
        'w' => 20,
        'h' => 20,
        'quality' => 90,
        'ext' => 'png',
    ], $overrides);
}

return [

    'a legitimate crop with a plain filename, default folder, still works' => function () {
        $base = t_savecrop_fixture();
        t_savecrop_png($base . '/var/tmp/src.png', 10, 20, 30);

        $uploader = new Core_Model_Lib_Uploader();
        $newName = $uploader->savecrop(t_savecrop_params());

        t_true(is_string($newName) && $newName !== '', 'a name is returned');
        t_true(is_file($base . '/var/tmp/' . $newName), 'the crop landed in the default (temp) folder');
        $pixel = t_savecrop_pixel($base . '/var/tmp/' . $newName);
        t_equal(10, $pixel['red'], 'image content is the real crop, not empty');
        t_equal(20, $pixel['green']);
        t_equal(30, $pixel['blue']);
    },

    'a legitimate crop into a real (not-yet-existing) images subfolder still works' => function () {
        $base = t_savecrop_fixture();
        t_savecrop_png($base . '/var/tmp/src.png', 1, 2, 3);
        $destFolder = $base . '/images/application/5/icon/';
        t_true(!is_dir($destFolder), 'fixture precondition: not created yet, like a fresh install');

        $uploader = new Core_Model_Lib_Uploader();
        $newName = $uploader->savecrop(t_savecrop_params([
            'dest_folder' => $destFolder,
            'new_name' => 'icon.png',
        ]));

        t_equal('icon.png', $newName);
        t_true(is_file($destFolder . 'icon.png'), 'the crop landed exactly where the server asked, created on demand');
    },

    'a "../" in file is reduced to a basename: it cannot escape the temp directory to read a file elsewhere' => function () {
        $base = t_savecrop_fixture();
        // The real secret lives OUTSIDE var/tmp (two levels up: var/tmp -> var -> base); a
        // same-named decoy lives INSIDE var/tmp. If `file` is contained to the temp directory,
        // reading "../../secret.png" resolves to the decoy, never to the real secret -- proven by
        // the pixel colour of the output crop.
        t_savecrop_png($base . '/secret.png', 255, 0, 0);
        t_savecrop_png($base . '/var/tmp/secret.png', 0, 255, 0);

        $uploader = new Core_Model_Lib_Uploader();
        $newName = $uploader->savecrop(t_savecrop_params(['file' => '../../secret.png']));

        t_true(is_file($base . '/var/tmp/' . $newName));
        $pixel = t_savecrop_pixel($base . '/var/tmp/' . $newName);
        t_equal(0, $pixel['red'], 'read the in-temp decoy (green), not the real secret (red) outside it');
        t_equal(255, $pixel['green']);
    },

    'a "../" in dest_folder that would land outside both the temp and images roots is refused' => function () {
        $base = t_savecrop_fixture();
        t_savecrop_png($base . '/var/tmp/src.png', 5, 5, 5);
        $escaped = $base . '/outside';
        t_true(!is_dir($escaped), 'fixture precondition');

        $uploader = new Core_Model_Lib_Uploader();
        $threw = false;
        try {
            $uploader->savecrop(t_savecrop_params([
                'dest_folder' => $base . '/images/../outside/evil/',
                'new_name' => 'evil.png',
            ]));
        } catch (\Throwable $e) {
            $threw = true;
        }

        t_true($threw, 'an escaping dest_folder is rejected rather than used');
        t_true(!is_dir($escaped), 'the escaping directory was never created, not even by mkdir() before the write');
        t_true(!is_file($escaped . '/evil/evil.png'));
    },

    'a "../" in new_name cannot climb out of an otherwise-legitimate, contained dest_folder' => function () {
        $base = t_savecrop_fixture();
        t_savecrop_png($base . '/var/tmp/src.png', 7, 8, 9);
        $destFolder = $base . '/images/application/5/icon/';
        // Pre-exists, like some other real, writable directory on the server: proves the escape
        // would actually have landed somewhere real, not merely failed for lack of a target.
        mkdir($base . '/outside', 0777, true);

        $uploader = new Core_Model_Lib_Uploader();
        $newName = $uploader->savecrop(t_savecrop_params([
            'dest_folder' => $destFolder,
            'new_name' => '../../../../outside/evil.png',
        ]));

        t_equal('evil.png', $newName, 'reduced to a basename');
        t_true(is_file($destFolder . 'evil.png'), 'written inside the contained dest_folder');
        t_true(!is_file($base . '/outside/evil.png'), 'did not climb out past dest_folder');
    },

    'a bare ".." file value is refused outright, not treated as an empty basename' => function () {
        $base = t_savecrop_fixture();
        t_savecrop_png($base . '/secret.png', 255, 0, 0);
        // basename('..') === '..' (PHP quirk: there is no "/" to strip, so it passes through
        // unchanged) -- SafePath::baseName() must treat that the same as "no safe name available".
        t_equal(null, \Siberian\SafePath::baseName('..'));
        t_equal(null, \Siberian\SafePath::baseName('.'));
        t_equal(null, \Siberian\SafePath::baseName(''));

        $uploader = new Core_Model_Lib_Uploader();
        $threw = false;
        try {
            $uploader->savecrop(t_savecrop_params(['file' => '..']));
        } catch (\Throwable $e) {
            $threw = true;
        }
        t_true($threw, 'a bare ".." file value is rejected');
    },

];
