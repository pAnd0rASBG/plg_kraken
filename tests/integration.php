<?php

/**
 * Integration test: runs uploads through the real com_media model of an installed Joomla.
 * Only the Kraken API is simulated, by shadowing the curl functions in the plugin's namespace.
 *
 * Usage: JOOMLA_ROOT=/path/to/a/disposable/joomla php tests/integration.php
 * WARNING: enables the plugin, overwrites its parameters and writes to images/kraken-test.
 */

namespace Itsp\Plugin\MediaAction\Kraken\Extension {
    final class FakeKraken
    {
        public static array $requests = [];
        public static bool $fail = false;
        public static string $url = '';
        public static string $result = '';
    }

    function curl_setopt($curl, int $option, mixed $value): bool
    {
        if ($option === CURLOPT_URL) {
            FakeKraken::$url = $value;
        }

        if ($option === CURLOPT_POSTFIELDS) {
            $data                   = json_decode($value['data'], true);
            FakeKraken::$requests[] = $data;
            $image                  = imagecreatefromstring($value['file']->data);
            $mime                   = getimagesizefromstring($value['file']->data)['mime'];
            imagepalettetotruecolor($image);
            ob_start();
            $data['webp'] || $mime === 'image/webp' ? imagewebp($image) : ($mime === 'image/gif' ? imagegif($image) : imagejpeg($image, null, 60));
            FakeKraken::$result = ob_get_clean();
        }

        return true;
    }

    function curl_exec($curl): string|bool
    {
        if (str_contains(FakeKraken::$url, 'api.kraken.io')) {
            return json_encode(FakeKraken::$fail
                ? ['success' => false, 'message' => 'Simulated failure']
                : ['success' => true, 'saved_bytes' => 2048, 'kraked_url' => 'https://dl.example/x']);
        }

        return FakeKraken::$result;
    }

    function curl_getinfo($curl, ?int $option = null): mixed
    {
        return 200;
    }
}

namespace {
    use Itsp\Plugin\MediaAction\Kraken\Extension\FakeKraken;
    use Joomla\CMS\Event\Model\PrepareFormEvent;
    use Joomla\CMS\Factory;
    use Joomla\CMS\Form\Form;
    use Joomla\CMS\Plugin\PluginHelper;
    use Joomla\CMS\User\UserFactoryInterface;
    use Joomla\Component\Media\Administrator\Exception\FileExistsException;
    use Joomla\Database\DatabaseInterface;

    $root = (string) realpath((string) getenv('JOOMLA_ROOT'));

    if (!is_file($root . '/configuration.php')) {
        fwrite(STDERR, "Set JOOMLA_ROOT to an installed, disposable Joomla.\n");
        exit(2);
    }

    // The session can only start as long as nothing was printed
    ob_start();

    $_SERVER += ['HTTP_HOST' => 'localhost', 'REQUEST_URI' => '/administrator/index.php', 'SCRIPT_NAME' => '/administrator/index.php', 'REQUEST_METHOD' => 'POST', 'HTTP_USER_AGENT' => 'test'];
    define('_JEXEC', 1);
    define('JPATH_BASE', $root . '/administrator');
    require JPATH_BASE . '/includes/defines.php';
    require JPATH_BASE . '/includes/framework.php';
    error_reporting(E_ALL);

    // Collect deprecations that are caused by the plugin (after Joomla registered its own handler)
    $deprecations = [];
    set_error_handler(function (int $no, string $msg, string $file, int $line) use (&$deprecations) {
        if ($no & (E_DEPRECATED | E_USER_DEPRECATED)) {
            // Only count what the plugin itself does, not what core does while it is on the call stack
            $trace  = debug_backtrace(DEBUG_BACKTRACE_PROVIDE_OBJECT, 3);
            $caller = $trace[2] ?? [];

            // Joomla 5.4 injects the dispatcher into every plugin itself, core plugins included
            if (str_ends_with($caller['file'] ?? '', '/src/Plugin/PluginHelper.php') && ($caller['function'] ?? '') === 'setDispatcher') {
                return true;
            }

            if (str_contains($file, '/media-action/kraken/')
                || str_contains($caller['file'] ?? '', '/media-action/kraken/')
                || is_a($caller['object'] ?? null, 'Itsp\Plugin\MediaAction\Kraken\Extension\Kraken')) {
                $deprecations[strtok($msg, "\n")] = true;
            }
        }

        return true;
    });

    $container = Factory::getContainer();
    $container->alias('session.web', 'session.web.administrator')
        ->alias('session', 'session.web.administrator')
        ->alias('JSession', 'session.web.administrator')
        ->alias(\Joomla\CMS\Session\Session::class, 'session.web.administrator')
        ->alias(\Joomla\Session\Session::class, 'session.web.administrator')
        ->alias(\Joomla\Session\SessionInterface::class, 'session.web.administrator');
    $app                  = $container->get(\Joomla\CMS\Application\AdministratorApplication::class);
    Factory::$application = $app;
    $app->createExtensionNamespaceMap();
    $app->loadLanguage($container->get(\Joomla\CMS\Language\LanguageFactoryInterface::class)->createLanguage('en-GB', false));

    $app->loadDocument();

    $db   = $container->get(DatabaseInterface::class);
    $uid  = (int) $db->setQuery('SELECT MIN(user_id) FROM #__user_usergroup_map WHERE group_id = 8')->loadResult();
    $app->loadIdentity($container->get(UserFactoryInterface::class)->loadUserById($uid));
    $params = json_encode(['apikey' => 'k', 'apisecret' => 's', 'krakendefaults' => 1, 'webp' => 1, 'lowercase' => 1]);
    $db->setQuery('UPDATE #__extensions SET enabled = 1, params = ' . $db->quote($params) . " WHERE type = 'plugin' AND folder = 'media-action' AND element = 'kraken'")->execute();

    $dir = $root . '/images/kraken-test';
    is_dir($dir) || mkdir($dir);

    $model   = $app->bootComponent('com_media')->getMVCFactory()->createModel('Api', 'Administrator', ['ignore_request' => true]);
    $adapter = 'local-images';
    $path    = '/kraken-test';

    $img = function (string $type): string {
        $i = imagecreatetruecolor(40, 40);
        imagefill($i, 0, 0, imagecolorallocate($i, 200, 30, 30));
        ob_start();
        ('image' . $type)($i);

        return ob_get_clean();
    };
    // Two graphic control extensions followed by an image descriptor: an animation as far as the plugin is concerned
    $gif      = $img('gif');
    $frame    = "\x21\xF9\x04\x00\x0A\x00\x00\x00" . substr($gif, strpos($gif, ',', 13 + 3 * (2 << (ord($gif[10]) & 7))), -1);
    $animated = substr($gif, 0, strpos($gif, ',', 13 + 3 * (2 << (ord($gif[10]) & 7)))) . "\x21\xFF\x0BNETSCAPE2.0\x03\x01\x00\x00\x00" . $frame . $frame . ';';

    $mime   = fn (string $f) => is_file("$dir/$f") ? getimagesize("$dir/$f")['mime'] : null;
    $failed = 0;
    $test   = function (string $name, callable $fn) use (&$failed, $dir, $app) {
        array_map('unlink', glob("$dir/*"));
        FakeKraken::$requests = [];
        FakeKraken::$fail     = false;
        $app->getInput()->json->set('override', false);

        try {
            $ok   = $fn();
            $note = $ok === true ? '' : ' got: ' . json_encode($ok);
        } catch (\Throwable $e) {
            $ok   = false;
            $note = ' ' . get_class($e) . ': ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine();
        }

        $failed += $ok === true ? 0 : 1;
        echo($ok === true ? 'PASS  ' : 'FAIL  ') . $name . $note . "\n";
    };
    $refuses = function (callable $fn): bool {
        try {
            $fn();
        } catch (FileExistsException) {
            return true;
        }

        return false;
    };

    echo 'Joomla ' . JVERSION . ', PHP ' . PHP_VERSION . "\n";

    $test('new JPG is converted to WebP', function () use ($model, $adapter, $path, $img, $mime) {
        $n = $model->createFile($adapter, 'photo.jpg', $path, $img('jpeg'), false);

        return [$n, $mime('photo.webp'), count(FakeKraken::$requests)] === ['photo.webp', 'image/webp', 1] ?: [$n, $mime('photo.webp'), count(FakeKraken::$requests)];
    });
    $test('upper case extension is handled', fn () => $model->createFile($adapter, 'IMG_1.JPG', $path, $img('jpeg'), false) === 'img_1.webp');
    $test('editing keeps name and format', function () use ($model, $adapter, $path, $img, $mime, $dir) {
        file_put_contents("$dir/Old.jpg", $img('jpeg'));
        $model->updateFile($adapter, 'Old.jpg', $path, $img('jpeg'));

        return $mime('Old.jpg') === 'image/jpeg' && count(glob("$dir/*")) === 1 && FakeKraken::$requests[0]['webp'] === false;
    });
    $test('API failure keeps the original', function () use ($model, $adapter, $path, $img, $mime) {
        FakeKraken::$fail = true;

        return $model->createFile($adapter, 'photo.jpg', $path, $img('jpeg'), false) === 'photo.jpg' && $mime('photo.jpg') === 'image/jpeg';
    });
    $test('animated GIF stays a GIF', fn () => $model->createFile($adapter, 'anim.gif', $path, $animated, false) === 'anim.gif' && $mime('anim.gif') === 'image/gif');
    $test('existing target is not overwritten (simple name)', function () use ($model, $adapter, $path, $img, $dir, $refuses) {
        file_put_contents("$dir/photo.webp", 'KEEP');

        return $refuses(fn () => $model->createFile($adapter, 'photo.jpg', $path, $img('jpeg'), false)) && file_get_contents("$dir/photo.webp") === 'KEEP' ?: 'file was overwritten: ' . json_encode(array_map('basename', glob("$dir/*")));
    });
    $test('existing target is not overwritten (umlaut)', function () use ($model, $adapter, $path, $img, $dir, $refuses) {
        file_put_contents("$dir/muller.webp", 'KEEP');

        return $refuses(fn () => $model->createFile($adapter, 'müller.jpg', $path, $img('jpeg'), false)) && file_get_contents("$dir/muller.webp") === 'KEEP' ?: 'file was overwritten: ' . json_encode(array_map('basename', glob("$dir/*")));
    });
    $test('existing target is not overwritten (brackets)', function () use ($model, $adapter, $path, $img, $dir, $refuses) {
        file_put_contents("$dir/photo 1.webp", 'KEEP');

        return $refuses(fn () => $model->createFile($adapter, 'photo (1).jpg', $path, $img('jpeg'), false)) && file_get_contents("$dir/photo 1.webp") === 'KEEP' ?: 'file was overwritten: ' . json_encode(array_map('basename', glob("$dir/*")));
    });
    $test('lower case option also applies to a leading umlaut', function () use ($model, $adapter, $path, $img) {
        $n = $model->createFile($adapter, 'Überblick.jpg', $path, $img('jpeg'), false);

        return $n === 'uberblick.webp' ?: $n;
    });
    $test('confirmed overwrite is allowed', function () use ($model, $adapter, $path, $img, $mime, $dir, $app) {
        file_put_contents("$dir/photo.webp", 'OLD');
        $app->getInput()->json->set('override', true);
        $model->createFile($adapter, 'photo.jpg', $path, $img('jpeg'), true);

        return $mime('photo.webp') === 'image/webp';
    });
    $test('confirmed overwrite replaces the file itself and leaves others alone', function () use ($model, $adapter, $path, $img, $mime, $dir, $app) {
        file_put_contents("$dir/photo.jpg", 'OLD');
        file_put_contents("$dir/photo.webp", 'KEEP');
        $app->getInput()->json->set('override', true);
        $n = $model->createFile($adapter, 'photo.jpg', $path, $img('jpeg'), true);

        return [$n, $mime('photo.jpg'), file_get_contents("$dir/photo.webp")] === ['photo.jpg', 'image/jpeg', 'KEEP'] ?: 'saved as ' . $n;
    });
    $test('confirmed overwrite keeps upper case letters', function () use ($model, $adapter, $path, $img, $mime, $dir, $app) {
        file_put_contents("$dir/Photo.webp", 'OLD');
        $app->getInput()->json->set('override', true);
        $n     = $model->createFile($adapter, 'Photo.webp', $path, $img('webp'), true);
        $files = array_map('basename', glob("$dir/*"));

        return [$n, $files, $mime('Photo.webp')] === ['Photo.webp', ['Photo.webp'], 'image/webp'] ?: [$n, $files];
    });
    $test('confirmed overwrite finds the file under its normalised name', function () use ($model, $adapter, $path, $img, $mime, $dir, $app) {
        file_put_contents("$dir/photo 1.jpg", 'OLD');
        $app->getInput()->json->set('override', true);
        $model->createFile($adapter, 'photo (1).jpg', $path, $img('jpeg'), true);
        $files = array_map('basename', glob("$dir/*"));

        return [$files, $mime('photo 1.jpg')] === [['photo 1.jpg'], 'image/jpeg'] ?: $files;
    });
    $test('edit form event is still handled', function () use ($app) {
        $calls = 0;
        PluginHelper::importPlugin('media-action', 'kraken', true, $app->getDispatcher());
        $form = new Form('com_media.file');
        $app->getDispatcher()->dispatch('onContentPrepareForm', new PrepareFormEvent('onContentPrepareForm', ['subject' => $form, 'data' => new \stdClass()]));

        foreach ($app->getDispatcher()->getListeners('onContentPrepareForm') as $l) {
            $o = is_array($l) ? $l[0] : (new \ReflectionFunction($l))->getClosureThis();
            $calls += is_a($o, 'Itsp\Plugin\MediaAction\Kraken\Extension\Kraken') ? 1 : 0;
        }

        return $calls >= 1;
    });
    $test('API secret is a password field and a saved secret survives saving the form again', function () use ($db) {
        // Simulates an existing site: the secret was saved while the field was still a text field
        $saved  = 'Ab3+/x=&"\' 9f';
        $params = json_encode(['apikey' => 'k', 'apisecret' => $saved]);
        $db->setQuery('UPDATE #__extensions SET params = ' . $db->quote($params) . " WHERE type = 'plugin' AND folder = 'media-action' AND element = 'kraken'")->execute();
        $stored = json_decode($db->setQuery("SELECT params FROM #__extensions WHERE type = 'plugin' AND folder = 'media-action' AND element = 'kraken'")->loadResult(), true);

        $form = Form::getInstance('plg_media-action_kraken.config.test', JPATH_PLUGINS . '/media-action/kraken/kraken.xml', ['control' => 'jform'], true, '/extension/config/fields');
        $form->bind(['params' => $stored]);
        $field = $form->getField('apisecret', 'params');

        if (strtolower($field->type) !== 'password') {
            return 'field type is ' . $field->type;
        }

        // The form must send the saved secret back unchanged, otherwise the next save empties it
        if (!preg_match('/<input[^>]*name="jform\[params\]\[apisecret\]"[^>]*>/', $field->input, $m)
            || !preg_match('/\svalue="([^"]*)"/', $m[0], $v)) {
            return 'no value in rendered input: ' . ($m[0] ?? $field->input);
        }

        $submitted = ['params' => ['apikey' => 'k', 'apisecret' => html_entity_decode($v[1], ENT_QUOTES | ENT_HTML5)]];
        $filtered  = $form->filter($submitted);

        if ($form->validate($filtered) !== true) {
            return 'validation failed';
        }

        return ($filtered['params']['apisecret'] ?? null) === $saved ?: 'saved again as ' . json_encode($filtered['params']['apisecret'] ?? null);
    });
    $test('no deprecations caused by the plugin', fn () => class_exists('Itsp\Plugin\MediaAction\Kraken\Extension\Kraken', false) && !$deprecations ?: array_keys($deprecations));

    array_map('unlink', glob("$dir/*"));
    rmdir($dir);
    echo $failed ? "$failed failed\n" : "all passed\n";
    exit($failed ? 1 : 0);
}
