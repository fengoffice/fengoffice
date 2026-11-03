<?php
/**
 * html_to_text() used to uppercase <b>/<strong> (lynx-style). That made mail-list
 * snippets disagree with the HTML body (e.g. @Jason → @JASON).
 *
 * html_to_text() is also used when saving outgoing body_plain and newsletter
 * text/plain parts; those now keep mixed case as well. Historical rows are not rewritten.
 *
 * Run from the Feng root: php plugins/mail/tests/html2text_bold_case_test.php
 * Exit code 0 when every check passes.
 */
error_reporting(E_ALL);
$root = dirname(__FILE__) . '/../../..';
chdir($root);

require_once $root . '/library/html2text/class.html2text.inc';

if (!function_exists('strlen_utf')) {
	function strlen_utf($string) {
		return mb_strlen($string, 'UTF-8');
	}
	function substr_utf($string, $start, $length = null) {
		return mb_substr($string, $start, $length, 'UTF-8');
	}
}

require_once $root . '/plugins/mail/application/helpers/functions.php';

$failures = 0;
$checks = 0;
function check($label, $expected, $actual) {
	global $failures, $checks;
	$checks++;
	if ($expected === $actual) {
		return;
	}
	$failures++;
	echo "FAIL: $label\n  expected: " . var_export($expected, true) . "\n  actual:   " . var_export($actual, true) . "\n";
}

function html_to_text_local($html) {
	$h2t = new html2text($html, array('width' => 0));
	return $h2t->get_text();
}

$html = 'Hello <strong>@Jason</strong>, are you logging in using <b>JStayer@dynamicenvironmental.com</b>?';
$text = html_to_text_local($html);
check('html2text keeps mixed-case mention', true, strpos($text, '@Jason') !== false);
check('html2text does not uppercase mention', false, strpos($text, '@JASON') !== false);
check('html2text keeps mixed-case email', true, strpos($text, 'JStayer@dynamicenvironmental.com') !== false);
check('html2text does not uppercase email', false, strpos($text, 'JSTAYER@DYNAMICENVIRONMENTAL.COM') !== false);

$stored_plain = 'Hello @JASON, are you logging in using JSTAYER@DYNAMICENVIRONMENTAL.COM?';
$preview = mail_list_preview_text($html, $stored_plain, 150);
check('list preview prefers HTML casing for mention', true, strpos($preview, '@Jason') !== false);
check('list preview does not use stored uppercase mention', false, strpos($preview, '@JASON') !== false);
check('list preview prefers HTML casing for email', true, strpos($preview, 'JStayer@dynamicenvironmental.com') !== false);

$plain_only = mail_list_preview_text('', $stored_plain, 20);
check('plain fallback is truncated', true, strlen_utf($plain_only) <= 23 && substr($plain_only, -3) === '...');

// 49999 ASCII bytes + 2-byte "é" starting at byte 50000. substr($html, 0, 50000)
// would split the character, preg_replace('/\s+/u') would return null, and the
// HTML-only snippet would be empty (PHP 8.4 also deprecates trim(null)).
$oversized = str_repeat('a', 49999) . "éHello @Jason";
check('oversized html is more than 50000 bytes', true, strlen($oversized) > 50000);
$oversized_preview = mail_list_preview_text($oversized, '', 150);
check('oversized utf-8 html-only snippet is not empty', true, $oversized_preview !== '');
check('oversized utf-8 html-only snippet is valid utf-8', true, mb_check_encoding($oversized_preview, 'UTF-8'));

$leaky = '<style>' . str_repeat('x', 50000) . '</style>Hello <strong>@Jason</strong>';
$leaky_preview = mail_list_preview_text($leaky, '', 150);
check('large style block is not leaked into snippet', false, strpos($leaky_preview, 'xx') !== false);
check('body after large style is used', true, strpos($leaky_preview, '@Jason') !== false);

if ($failures) {
	echo "$failures / $checks checks failed\n";
	exit(1);
}
echo "OK: $checks checks passed\n";
exit(0);
