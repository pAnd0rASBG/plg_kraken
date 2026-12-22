![Kraken Image Optimization Plugin for Joomla](docs/images/banner.png)

# Kraken Image Optimization Plugin for Joomla

[![Tests](https://github.com/pAnd0rASBG/plg_kraken/actions/workflows/tests.yml/badge.svg)](https://github.com/pAnd0rASBG/plg_kraken/actions/workflows/tests.yml)

Optimizes every image you upload in the Joomla Media Manager through [kraken.io](https://kraken.io/?ref=1689ba61070f). Enter your API credentials once, and you and your editors no longer have to think about image sizes.

## Features

- Optimizes JPG, PNG, GIF and WebP images when they are uploaded or edited in the Media Manager
- Converts new images to WebP (animated GIFs stay GIFs)
- Converts file names to lowercase
- Lossy or lossless optimization, with adjustable quality and chroma subsampling
- Removes metadata, or keeps the parts you choose
- Shows how much file size was saved
- Keeps the original image if the optimization fails, and shows the reason

Images that are already on your site are not changed until you edit or replace them.

## Requirements

- Joomla 5.4 or 6.x
- PHP 8.1 or later with the cURL extension
- A kraken.io account ([sign up here](https://kraken.io/signup/?ref=1689ba61070f), a free account is available)

For Joomla 4 and 5.0 to 5.3, use [version 2.0.5](https://github.com/pAnd0rASBG/plg_kraken/releases/tag/2.0.5).

## Installation

1. Download `plg_kraken-x.y.z.zip` from the [latest release](https://github.com/pAnd0rASBG/plg_kraken/releases/latest).
2. In the Joomla administrator, go to **System > Install > Extensions** and upload the package.
3. Go to **System > Manage > Plugins**, search for "kraken" and open the plugin.
4. Enter your API key and API secret from the [kraken.io API dashboard](https://kraken.io/account/api-credentials/?ref=1689ba61070f).
5. Enable the plugin and save.

Upload an image to check that it works: a message tells you how much was saved. New versions are offered through the Joomla updater.

## Settings

The defaults suit most sites. You can change them in the **Advanced** tab:

| Setting | Default | Description |
|---|---|---|
| Use Kraken default settings | Yes | Lossy optimization with the quality chosen by Kraken. Set to No to use the next three settings. |
| Choose Optimization | Lossy | Lossy gives the smallest files, lossless does not affect the quality. |
| Image Quality | 70 % | Lossy optimization only. |
| Chroma Subsampling | 4:2:0 | Lossy optimization only. 4:4:4 gives the highest quality and larger files. |
| Preserve Metadata | No | Set to Yes to keep the ICC colour profile, date, copyright, geotags or Exif orientation. Each can be chosen separately. |
| Auto orientation | No | Rotates the image based on its Exif data. |
| Convert to WebP | Yes | New images only. Existing images keep their name and format when you edit or replace them. |
| Convert filename to lowercase | Yes | New images only. |
| Verify SSL peer certificate | Yes | Turning this off is **not recommended**, see below. |

## Good to know

- **Privacy:** images are sent to kraken.io for optimization. Keep this in mind if you upload confidential images or personal data.
- **SSL certificate errors:** these mostly happen on Windows if `curl.cainfo` is not configured in `php.ini`. Configure it there instead of turning the verification off.

## Development

`tests/run.sh` installs the latest release of a Joomla series together with the plugin and runs the integration test. The Kraken API is simulated, so you need no credentials.

```bash
tests/run.sh 5.4
tests/run.sh 6
```

You need PHP, MySQL, Git, cURL, zip and unzip. Set the database connection with `DB_HOST`, `DB_USER`, `DB_PASS` and `DB_NAME`.

**Warning:** the script drops and recreates the database `DB_NAME` (default: `kraken_test`).

Found a bug or have an idea? Please [open an issue](https://github.com/pAnd0rASBG/plg_kraken/issues).

## License

GNU General Public License version 2 or later, see [LICENSE](LICENSE).

## Donate

If you like the plugin, please feel free to donate to the author, highly appreciated :)

[![Donate](https://www.paypalobjects.com/en_US/i/btn/btn_donateCC_LG.gif)](https://www.paypal.com/cgi-bin/webscr?cmd=_s-xclick&hosted_button_id=PGLBLNLBN8RVQ)
