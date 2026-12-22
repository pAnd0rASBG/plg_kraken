# plg_kraken

Joomla media-action plugin that optimises uploaded images through kraken.io.
Supported: Joomla 5.4 and 6.x, PHP 8.1 and later.

## Workflow

1. For a bug, first add a failing test to `tests/integration.php`, then fix it.
2. Run `tests/run.sh 5.4` and `tests/run.sh 6`. Both must pass before you push.
3. After three failed attempts, stop and describe what you found.
4. One topic per commit. Keep fixes and refactoring apart, and do not reformat untouched code.

## Never

- Change `manifest.xml`: on `master` it is the live update server for every installed site.
- Change the version number in `kraken.xml`, create tags or merge. Releases are made with the Release workflow, started by a human.
- Weaken, skip or delete a test to make it pass.
- Change `.github/` or the update server URL.
- Call the real Kraken API or write credentials to code, logs or comments.

## Joomla rules

- `getSubscribedEvents()` must merge `parent::getSubscribedEvents()`, otherwise the edit form event is lost silently.
- Use typed event classes and `getApplication()`. No `$app` property, no dispatcher in `services/provider.php`.
- Check for existing files with the normalised name (`getSafeName()`), because Joomla renames files when it saves them.
- If you use Rector, review every change: it is known to break the first rule.

## Report

Say what changed and why, the test result for each Joomla version, and what a human should check.
