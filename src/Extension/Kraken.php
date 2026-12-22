<?php

/**
 * @package     Itsp.Plugin
 * @subpackage  Media-Action.kraken
 *
 * @copyright   (C) 2017 Christoph Schafflinger
 * @license     GNU General Public License version 2 or later; see LICENSE.txt
 */

namespace Itsp\Plugin\MediaAction\Kraken\Extension;

use Joomla\CMS\Event\Model\BeforeSaveEvent;
use Joomla\Component\Media\Administrator\Exception\FileExistsException;
use Joomla\Component\Media\Administrator\Exception\FileNotFoundException;
use Joomla\Component\Media\Administrator\Plugin\MediaActionPlugin;
use Joomla\Event\SubscriberInterface;
use Joomla\Filesystem\File;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

/**
 * Media Manager Kraken Action
 *
 * @since  2.0.0
 */
final class Kraken extends MediaActionPlugin implements SubscriberInterface
{
	/**
	 * Kraken authentication object
	 *
	 * @var array
	 * @since version 2.0.0
	 */
	protected array $auth = array();

	/**
	 * Returns an array of events this subscriber will listen to.
	 *
	 * @return  array
	 *
	 * @since   2.1.0
	 */
	public static function getSubscribedEvents(): array
	{
		return array_merge(parent::getSubscribedEvents(), [
			'onContentBeforeSave' => 'onContentBeforeSave',
		]);
	}

    /**
     * The save event.
     *
     * @param   BeforeSaveEvent  $event  The event instance
     *
     * @return  void
     *
     * @since   4.0.0
     */
	public function onContentBeforeSave(BeforeSaveEvent $event): void
    {
        $context = $event->getContext();
        $item    = $event->getItem();
        $isNew   = $event->getIsNew();

        if ($context != 'com_media.file') {
            return;
        }

		// skip if upload is not an image
	    if (!in_array($item->extension, ['jpg', 'jpeg', 'png', 'gif', 'webp'])) {
		    return;
	    }

		// set up authentication object from plugin params
	    $this->auth = array(
		    "auth" => array(
			    "api_key" => $this->params->get('apikey', 0),
			    "api_secret" => $this->params->get('apisecret', 0)
		    )
	    );

		// set up the kraken params
	    $kParams = array (
			"file" => $item->data,
		    "wait" => true
	    );

	    if(!$this->params->get('krakendefaults', 1)){
		    // "Use Kraken Defaults" set to no
		    if($this->params->get('optimization', 1)){
			    // Lossy Optimization Settings
			    $kParams["lossy"] = true;
			    $kParams["quality"] = (int)$this->params->get('qual', 70);
			    $kParams["sampling_scheme"] = $this->params->get('chroma', '4:2:0');
		    }else{
			    // Lossless Optimization
			    $kParams["lossy"] = false;
		    }
	    }else{
		    $kParams["lossy"] = true;
	    }

	    // Meta Settings (independent of the optimization settings)
	    if($this->params->get('metapreserve', 0)){
		    // Preserve some or all Meta Data
		    $meta = array();
		    foreach (['profile', 'date', 'copyright', 'geotag', 'orientation'] as $tag) {
			    if ($this->params->get('meta' . $tag, 0)) {
				    $meta[] = $tag;
			    }
		    }
		    $kParams["preserve_meta"] = $meta;
	    }

	    // Image Orientation
	    $kParams["auto_orient"] = (bool) $this->params->get('autoorientation', 0);

	    // Joomla also reports a confirmed overwrite as new, but the file the user agreed to replace already exists
	    if ($isNew && $this->isOverride() && $this->fileExists($item->adapter, $item->path . '/' . $this->getSafeName($item->name))) {
		    $isNew = false;
	    }

	    // Only convert new files: an existing file has to keep its name and format when it is edited.
	    // Also skip WebP conversion if animated gif (unsupported by Kraken at this point)
	    $kParams["webp"] = $isNew
		    && $item->extension !== 'webp'
		    && $this->params->get('webp', 0)
		    && !$this->checkAnimation($item->data);

	    // The name the optimized file is going to be saved as
	    $newName = $item->name;

	    if ($isNew) {
		    if ($kParams["webp"]) {
			    $newName = preg_replace('/\.[^.]+$/', '.webp', $newName);
		    }

		    // The adapter saves the file under a normalised name, so continue with that one
		    $newName = $this->getSafeName($newName);

		    if ($this->params->get('lowercase', 1)) {
			    $newName = strtolower($newName);
		    }

		    // Joomla only checked the original name, so make sure we don't silently overwrite another file
		    if ($newName !== $item->name && !$this->isOverride() && $this->fileExists($item->adapter, $item->path . '/' . $newName)) {
			    throw new FileExistsException();
		    }
	    }

	    $type = IMAGETYPE_JPEG;

	    switch ($item->extension) {
		    case 'gif':
			    $type = IMAGETYPE_GIF;
			    break;
		    case 'png':
			    $type = IMAGETYPE_PNG;
			    break;
		    case 'webp':
			    $type = IMAGETYPE_WEBP;
	    }

	    $kParams["mime"] = image_type_to_mime_type($type);
		$kParams["name"] = $item->name;

	    $response = $this->upload($kParams);

	    if ($response->success === true) {
		    $this->getApplication()->enqueueMessage('Kraken saved ' . $this->formatSizeUnits($response->saved_bytes ?? 0), 'info');
			if ($kParams["webp"]) {
				$item->extension = 'webp';
			}
			$item->name = $newName;
			$item->data = $response->data;
	    } else {
		    // The original image is kept
		    $this->getApplication()->enqueueMessage('Kraken failed: ' . $response->error, 'error');
	    }
	}

	/**
	 * Checks if the user confirmed to overwrite existing files.
	 *
	 * @return bool
	 *
	 * @since 2.0.5
	 */
	private function isOverride(): bool
	{
		$input = $this->getApplication()->getInput();

		// The web services API overrides by default when updating a file
		return (bool) $input->json->get('override', $input->getMethod() === 'PATCH');
	}

	/**
	 * Normalises a file name the same way as the local filesystem adapter does when it creates a file.
	 *
	 * @param string $name The file name
	 *
	 * @return string The normalised name, or the given one if nothing would be left of it
	 *
	 * @since 2.1.0
	 */
	private function getSafeName(string $name): string
	{
		$safeName  = File::makeSafe($name);
		$extension = File::getExt($safeName);

		if ($safeName === '' || $extension === '') {
			// Let the adapter decide
			return $name;
		}

		return substr($safeName, 0, -\strlen($extension)) . strtolower($extension);
	}

	/**
	 * Checks if a file exists in the given media adapter.
	 *
	 * @param string $adapter The media adapter
	 * @param string $path    The path of the file
	 *
	 * @return bool
	 *
	 * @since 2.0.5
	 */
	private function fileExists(string $adapter, string $path): bool
	{
		try {
			$this->getApplication()->bootComponent('com_media')->getMVCFactory()
				->createModel('Api', 'Administrator', ['ignore_request' => true])
				->getFile($adapter, $path);
		} catch (FileNotFoundException $e) {
			return false;
		}

		return true;
	}

	/**
	 * Uploads a file to the Kraken API.
	 *
	 * @param array $kParams An array of parameters for the file upload. It must contain the 'file', 'name', and 'mime' keys.
	 *
	 * @return object The response object from the Kraken API. It contains the 'success' key, which is a boolean indicating whether
	 *                the upload was successful, and the 'error' key, which is a string containing the error message if the upload failed.
	 *                If the upload was successful, it also contains the 'data' key, which contains the response from the Kraken API.
	 *
	 * @since 2.0.0
	 */
	private function upload(array $kParams = array()): object
	{
		if (empty($kParams['file'])) {
			$response = new \StdClass();
			$response->success = false;
			$response->error = "File parameter was not provided";
			return $response;
		}

        if (!class_exists('CURLStringFile' )) {
            // pre PHP 8.1
            $tmpfile = JPATH_ROOT . '/tmp/' . $kParams['name'];
            file_put_contents($tmpfile, $kParams['file']);
            $file = new \CURLFile($tmpfile);
        } else {
            // PHP >= 8.1
            $file = new \CURLStringFile($kParams['file'], $kParams['name'], $kParams['mime']);
        }

		// Without conversion the format stays the same, go by the content as the extension might be wrong
		$expectedMime = $kParams['webp'] ? 'image/webp' : (@getimagesizefromstring($kParams['file'])['mime'] ?? $kParams['mime']);

		unset($kParams['file']);
		unset($kParams['name']);
		unset($kParams['mime']);

		$data = array_merge(array(
			"file" => $file,
			"data" => json_encode(array_merge($this->auth, $kParams))
		));

		$curl = curl_init();
		curl_setopt($curl, CURLOPT_URL, 'https://api.kraken.io/v1/upload');

		// Force continue-100 from server
		curl_setopt($curl, CURLOPT_USERAGENT, "Mozilla/5.0 (Windows NT 6.1; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/40.0.2214.85 Safari/537.36");
		curl_setopt($curl, CURLOPT_POST, 1);
		curl_setopt($curl, CURLOPT_RETURNTRANSFER, 1);
		curl_setopt($curl, CURLOPT_POSTFIELDS, $data);
		curl_setopt($curl, CURLOPT_FAILONERROR, 0);
        curl_setopt($curl, CURLOPT_SSL_VERIFYPEER, $this->params->get('verifypeer', 1));
		curl_setopt($curl, CURLOPT_TIMEOUT, 30);

		$response = json_decode((string) curl_exec($curl));

        if (!class_exists('CURLStringFile' )) {
            // pre PHP 8.1 - remove temp file
            unlink($tmpfile);
        }

		if (!\is_object($response)) {
			// No valid answer from the API
			$response = new \StdClass();
			$response->success = false;
			$response->error = $this->getCurlError($curl);
		} elseif (($response->success ?? false) !== true || empty($response->kraked_url)) {
			// The API returned an error
			$response->success = false;
			$response->error = $response->message ?? $response->error ?? $this->getCurlError($curl);
		} else {
			curl_setopt($curl, CURLOPT_HTTPGET, true);
			curl_setopt($curl, CURLOPT_URL, $response->kraked_url);
			$data = curl_exec($curl);

			if (!\is_string($data) || curl_getinfo($curl, CURLINFO_HTTP_CODE) !== 200) {
				$response->success = false;
				$response->error = 'Download failed - ' . $this->getCurlError($curl);
			} elseif ((@getimagesizefromstring($data)['mime'] ?? '') !== $expectedMime) {
				$response->success = false;
				$response->error = 'Downloaded file is not a valid ' . $expectedMime . ' image';
			} else {
				$response->data = $data;
			}
		}

		return $response;
	}

	/**
	 * Returns a description of the last cURL error, or the HTTP status if the transfer itself succeeded.
	 *
	 * @param \CurlHandle|resource $curl The cURL handle
	 *
	 * @return string
	 *
	 * @since 2.0.5
	 */
	private function getCurlError($curl): string
	{
		return curl_errno($curl)
			? 'cURL Error: ' . curl_error($curl)
			: 'Unexpected response (HTTP ' . curl_getinfo($curl, CURLINFO_HTTP_CODE) . ')';
	}

	/**
	 * Formats the given number of bytes into a human-readable string representation.
	 *
	 * @param int $bytes The number of bytes to format.
	 * @return string The formatted string representation of the number of bytes.
	 *
	 * @since 1.0.0
	 */
	private function formatSizeUnits($bytes): string
	{
		if ($bytes >= 1073741824)
		{
			$bytes = number_format($bytes / 1073741824, 2) . ' GB';
		}
		elseif ($bytes >= 1048576)
		{
			$bytes = number_format($bytes / 1048576, 2) . ' MB';
		}
		elseif ($bytes >= 1024)
		{
			$bytes = number_format($bytes / 1024, 2) . ' KB';
		}
		elseif ($bytes > 1)
		{
			$bytes = $bytes . ' bytes';
		}
		elseif ($bytes == 1)
		{
			$bytes = $bytes . ' byte';
		}
		else
		{
			$bytes = '0 bytes';
		}

		return $bytes;
	}

	/**
	 * Checks if the given image contains an animation by looking for a specific pattern.
	 *
	 * @param   string  $img  The image to check.
	 *
	 * @return bool Returns true if the image contains an animation, false otherwise.
	 * @since 2.0.4
	 */
	private function checkAnimation(string $img): bool
	{
		$count = preg_match_all('#\x00\x21\xF9\x04.{4}\x00(\x2C|\x21)#s', $img);

		return $count > 1;
	}
}
