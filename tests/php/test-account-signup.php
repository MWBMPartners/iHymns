<?php

declare(strict_types=1);

/**
 * iHymns - joining by yourself needs an email address (#2300, plan phase W2, D-035/D-036)
 * ============================================================================
 *
 * ELI5
 * ----
 * Checks the one rule: a person making their own account must give an email address. The very first
 * account on a new site, and accounts an administrator makes, are exempt. Accounts that already
 * exist are never touched.
 *
 * Detailed (rule #34: derived from the tree, then proven able to fail)
 *  1. PURE: the truth table of accountSignupEmailDecision() (status plus a machine `reason` word).
 *  2. TREE: auth_register in api.php must call the rule BEFORE any account is written, with the
 *     account count and the admin check as its inputs (so no other path can quietly skip it);
 *     the refusal must be 400 and carry the reason word; no other exemption is hard-coded in the
 *     handler (the only two inputs are the count and the admin flag).
 *  3. TREE: auth_login and the other sign-in actions are not touched by the rule (old accounts
 *     with no email can still sign in) - the rule is only called from auth_register.
 *  4. NOT RUN here: a real registration against a database (needs IHYMNS_TEST_DSN and a web server).
 *
 *   php tests/php/test-account-signup.php
 */

$repo = dirname(__DIR__, 2);
$web  = $repo . '/appWeb/public_html';
require_once $web . '/includes/account_signup.php';

$fail = 0;
function chk(string $label, bool $cond, string $detail = ''): void
{
    global $fail;
    echo ($cond ? '  PASS  ' : '  FAIL  ') . $label . ($cond || $detail === '' ? '' : " - $detail") . "\n";
    if (!$cond) { $fail++; }
}

echo "the rule\n";
$d = 'accountSignupEmailDecision';
chk('own sign-up with an address is fine', $d(5, false, 'a@x.org')['ok'] === true);
$r = $d(5, false, '');
chk('own sign-up with no address is refused 400 email_required', !$r['ok'] && $r['status'] === 400 && $r['reason'] === 'email_required');
chk('the very first account on a new site needs none', $d(0, false, '')['ok'] === true);
chk('an account made by an administrator needs none', $d(5, true, '')['ok'] === true);
chk('the reason word is the exported constant', ACCOUNT_SIGNUP_REASON_EMAIL_REQUIRED === 'email_required');

echo "the tree\n";
$api = (string)file_get_contents($web . '/api.php');
$a = strpos($api, "case 'auth_register':");
$b = strpos($api, "case 'auth_login':", $a !== false ? $a : 0);
$reg = ($a !== false && $b !== false) ? substr($api, $a, $b - $a) : '';
chk('auth_register body found', $reg !== '', 'could not slice auth_register');
$call  = strpos($reg, 'accountSignupEmailDecision(');
$write = strpos($reg, 'INSERT INTO tblUsers');
chk('auth_register asks the rule', $call !== false);
chk('...before it writes the account', $call !== false && $write !== false && $call < $write);
chk('the rule is given the account count and the admin flag, nothing else exempts', (bool)preg_match('/accountSignupEmailDecision\(\s*\$userCount\s*,\s*\$regByAdmin\s*,\s*\$regEmail\s*\)/', $reg));
$count = strpos($reg, '$userCount = ');
chk('the account count is read in the handler before the rule uses it', $count !== false && $call !== false && $count < $call);
chk('the admin flag only comes from a signed-in admin or global_admin', (bool)preg_match("/getAuthenticatedUser\(\)[\s\S]{0,200}in_array\(\\\$regActor\['Role'\] \?\? '', \['admin', 'global_admin'\], true\)/", $reg));
chk('the refusal sends the status the rule gave and the reason word', (bool)preg_match("/'reason'\s*=>\s*\\\$regEmailRule\['reason'\][\s\S]{0,60}\\\$regEmailRule\['status'\]/", $reg));

$callers = [];
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($repo . '/appWeb', FilesystemIterator::SKIP_DOTS));
foreach ($it as $f) {
    if ($f->isFile() && substr($f->getFilename(), -4) === '.php' && !str_contains($f->getPathname(), '/lib/')
        && !str_ends_with($f->getPathname(), 'includes/account_signup.php')
        && str_contains((string)file_get_contents($f->getPathname()), 'accountSignupEmailDecision(')) {
        $callers[] = substr($f->getPathname(), strlen($repo) + 1);
    }
}
chk('only api.php calls the rule (the admin APIs and the login paths never do)', $callers === ['appWeb/public_html/api.php'], implode(',', $callers));
$login = substr($api, (int)$b, 4000);
chk('auth_login does not look at the email rule (old accounts with no address still sign in)', !str_contains($login, 'accountSignupEmailDecision'));

echo "\nNOT RUN: a real registration against a database and web server (needs IHYMNS_TEST_DSN).\n";
echo $fail ? "\n$fail check(s) FAILED\n" : "\nAll signup checks passed.\n";
exit($fail ? 1 : 0);
