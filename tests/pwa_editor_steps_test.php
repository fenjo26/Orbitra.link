<?php
// tests/pwa_editor_steps_test.php
//
// The PWA editor's wizard: General -> Screens -> Store -> Reviews, the last two
// present only while the store listing is in the funnel. "Next" is switched
// off on the LAST step, taken from the step list.
//
// Why this is pinned by the source: the button used to carry a fixed index,
// `disabled={step === 2}`, which was right while the wizard had three steps
// and "Store" was the last of them. On 2026-09-07 the Screens step was
// inserted in front of "Store"; the index kept pointing at "Store", so "Next"
// was dead on that step and the Reviews step could not be reached from the
// wizard at all (found on 2026-11-30, while checking the root-site work: an
// operator fills the store page, presses Next, and nothing happens).
//
// The step logic lives inside a React component, out of reach of the PHP
// harness, so the wiring is read from the source.
//
// Run: php tests/pwa_editor_steps_test.php

$ok = true;
$check = static function (bool $cond, string $message) use (&$ok): void {
    echo ($cond ? "✓ " : "FAILED: ") . $message . "\n";
    if (!$cond) {
        $ok = false;
    }
};

$src = file_get_contents(dirname(__DIR__) . '/frontend/src/components/PwaEditor.jsx');
$check(is_string($src) && $src !== '', 'PwaEditor.jsx is readable');

// The list the button must follow: Reviews is the last entry, after Store.
$check(strpos($src, "t('pwa.stepStore'), t('pwa.stepReviews')") !== false,
    'the wizard lists Store and then Reviews as its last two steps');

// "Next" is disabled from the list's length, never from a fixed step index.
$check(preg_match('/const nextDisabled = step >= steps\.length - 1;/', $src) === 1,
    '"Next" is switched off by the length of the step list');
$check(substr_count($src, 'disabled={nextDisabled}') === 1,
    'the Next button reads that flag');
$check(preg_match('/<button[^>]*?onClick=\{handleNext\}[^>]*?disabled=\{nextDisabled\}/s', $src) === 1,
    'the button wired to handleNext is the one that carries the flag');
$check(preg_match('/onClick=\{handleNext\}[^>]*?disabled=\{step === \d+\}/s', $src) !== 1,
    'no fixed step index disables the Next button any more');

// A switched-off button must look switched off: it is the primary action and
// used to look identical whether live or dead.
$check(preg_match('/disabled=\{nextDisabled\}\s+style=\{nextDisabled \|\| !stepValid\(step\) \? \{ opacity: 0\.55/s', $src) === 1,
    'the switched-off Next button is dimmed');

if (!$ok) {
    exit(1);
}
echo "\nPWA editor step wiring OK.\n";
