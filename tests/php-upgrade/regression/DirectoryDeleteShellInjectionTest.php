<?php
/**
 * Core_Model_Directory::delete() ran `exec("rm -Rf '{$src}'")`: $src was interpolated
 * into a single-quoted shell argument with zero escaping. A path containing a quote
 * could break out of the argument and run arbitrary shell commands. Reachable from
 * Application/controllers/Customization/FeaturesController::importApplication(), which
 * builds its path straight from the client-supplied upload filename.
 *
 * duplicate() and zip() in the same file built their exec() commands the same way
 * (raw interpolation, no escaping at all), so they are covered here too.
 */
$siberian = dirname(__DIR__, 3) . '/siberian';
require_once $siberian . '/app/sae/modules/Core/Model/Directory.php';

function t_dir_del_src($path)
{
    return file_get_contents(dirname(__DIR__, 3) . '/siberian/' . $path);
}

return [
    'a quote in the path cannot run a command via delete()' => function () {
        $marker = sys_get_temp_dir() . '/sib-dir-del-pwned-' . getmypid() . '-' . uniqid();
        $evil = "x'; touch {$marker}; echo '";

        Core_Model_Directory::delete($evil);

        t_true(!is_file($marker), 'injected command must not run');
        @unlink($marker);
    },

    'a legitimate directory is still removed by delete()' => function () {
        $dir = sys_get_temp_dir() . '/sib-dir-del-' . getmypid() . '-' . uniqid();
        mkdir($dir, 0775, true);
        file_put_contents($dir . '/file.txt', 'x');

        Core_Model_Directory::delete($dir);

        t_true(!is_dir($dir), 'directory removed as before');
    },

    'a legitimate path with spaces is still removed by delete()' => function () {
        $dir = sys_get_temp_dir() . '/sib dir del ' . getmypid() . ' ' . uniqid();
        mkdir($dir, 0775, true);

        Core_Model_Directory::delete($dir);

        t_true(!is_dir($dir), 'path with spaces removed as before');
    },

    'delete() uses the escaped form, not raw interpolation' => function () {
        $src = t_dir_del_src('app/sae/modules/Core/Model/Directory.php');
        t_true(strpos($src, "exec(\"rm -Rf '{\$src") === false, 'raw interpolation is gone');
        t_true(strpos($src, "exec('rm -Rf ' . escapeshellarg(\$src)") !== false);
    },

    'duplicate() and zip() also quote their arguments' => function () {
        $src = t_dir_del_src('app/sae/modules/Core/Model/Directory.php');
        t_true(strpos($src, 'exec("cp -R \"$src/\"* \"$dst\""') === false, 'duplicate() raw interpolation (mac) is gone');
        t_true(strpos($src, 'exec("mkdir \"$dst\""') === false, 'duplicate() raw interpolation (mkdir) is gone');
        t_true(strpos($src, 'exec("cp -rH \"$src/\"* \"$dst\""') === false, 'duplicate() raw interpolation is gone');
        t_true(strpos($src, "exec('cp -R ' . escapeshellarg(") !== false);
        t_true(strpos($src, "exec('mkdir ' . escapeshellarg(") !== false);
        t_true(strpos($src, "exec('cp -rH ' . escapeshellarg(") !== false);

        t_true(strpos($src, 'exec("cd \"$source\"; zip') === false, 'zip() raw interpolation is gone');
        t_true(strpos($src, "exec('cd ' . escapeshellarg(\$source) . '; zip") !== false);
    },

    'the import upload flow reduces the client filename to a basename' => function () {
        $src = t_dir_del_src(
            'app/sae/modules/Application/controllers/Customization/FeaturesController.php'
        );
        t_true(
            strpos($src, "basename(\$_FILES['files']['name'][0])") !== false,
            'the client-supplied filename is sanitized before it is used in a path'
        );
    },
];
