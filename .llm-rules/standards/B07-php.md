# B7. PHP

**Part of:** LLM Standing Rules, Part B (standards). See `../00-core-rules.md`.
**Applies to:** all PHP code.
**Checked:** by the automated checks (B11) and by cross-LLM review (A6).

## B7.1 PHP versions

1. **Target PHP 8.5 and 8.6** as the core backend language, while **staying compatible with PHP 8.4**.
   - PHP 8.6 was released on 19 November 2026. Migration guide: <https://www.php.net/manual/en/migration86.php>
   - PHP 8.4 stops getting bug fixes on 31 December 2026, but keeps getting security fixes until 31 December 2028.
2. **Use PHP 8.6 where it helps.** When working on a PHP project, look for places where PHP 8.6 features would improve the code, and fix anything PHP 8.6 deprecates. Never break PHP 8.4 or 8.5 while doing so.
3. **Where behaviour differs between versions, check the version** using `PHP_VERSION_ID`. Use the PHP 8.6 approach on 8.6, and the approach suited to 8.5 and 8.4 on those versions.
4. **New PHP 8.6 *syntax* must go in its own file.** PHP 8.4 and 8.5 cannot even read a file that contains 8.6-only syntax, so a version check inside the same file is not enough. Put the 8.6-only code in a separate file and load it only on 8.6:

   ```php
   // PHP_VERSION_ID is a predefined constant, e.g. 80600 for PHP 8.6.0.
   // Docs: https://www.php.net/manual/en/reserved.constants.php
   if (PHP_VERSION_ID >= 80600) { // True on PHP 8.6 or newer
       require __DIR__ . DIRECTORY_SEPARATOR . 'compat' . DIRECTORY_SEPARATOR . 'php86.php'; // Load the PHP 8.6 version
   } else { // Otherwise this is PHP 8.4 or 8.5
       require __DIR__ . DIRECTORY_SEPARATOR . 'compat' . DIRECTORY_SEPARATOR . 'php84.php'; // Load the PHP 8.4/8.5 version
   }
   ```

   New *functions* (as opposed to new syntax) can sit behind an ordinary version check in the same file.
5. **Merge and deploy checks must test on PHP 8.4, 8.5 and 8.6.** Lint every changed PHP file (`php -l`) on all three versions, and run the test suite on all three where one exists (B2, B11). A failure on any version blocks the merge or deploy.

## B7.2 PHP code style

1. **Write everything in full form, with no shorthand:**
   - Always use braces `{ }` for every block (`if`, `elseif`, `else`, `for`, `foreach`, `while`, `do`, `switch`), even when the block is one line.
   - Don't use the alternative syntax (`if (): … endif;`, `foreach (): … endforeach;`, `switch (): … endswitch;` and so on).
   - Don't use the ternary operator `? :`, the short ternary `?:`, the null-coalescing operators `??` / `??=`, or `match`. Write them out in full as `if` / `else` (with `isset()` where needed) or as `switch` with an explicit `break` in every `case`.

   ```php
   // Not this:
   $label = $count > 0 ? 'Items' : 'Empty';

   // This:
   if ($count > 0) { // There is at least one item
       $label = 'Items'; // Show the "Items" label
   } else { // There are no items
       $label = 'Empty'; // Show the "Empty" label
   }
   ```

2. **Use PHP's built-in constants instead of hard-coded values.** This covers:
   - Predefined constants: <https://www.php.net/manual/en/dir.constants.php>
   - Reserved constants: <https://www.php.net/manual/en/reserved.constants.php>
   - Magic constants: <https://www.php.net/manual/en/language.constants.magic.php>

   Examples: `PHP_EOL` for line endings in output and log files, `DIRECTORY_SEPARATOR` instead of `'/'`, `__DIR__` instead of `dirname(__FILE__)`, `PHP_VERSION_ID`, `PHP_INT_MAX`, `E_ALL`, and the `ENT_*` constants used with `htmlspecialchars()`.
3. **Code reviews check both points above** and replace any code that doesn't follow them.
4. **Static analysis:** PHP code passes a static-analysis tool (for example PHPStan) in the automated checks (B11). Run it at the strictest level the codebase can pass, and raise the level over time.
