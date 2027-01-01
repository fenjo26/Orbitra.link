<?php
// tests/editor_single_save_button_test.php
//
// Every entity editor (PWA landing, campaign, offer, landing, traffic source)
// has ONE save button. It saves, flashes "Saved!" on the button and leaves the
// editor open; the operator closes the window when done.
//
// Until 2026-11-30 each editor carried two buttons, "Save changes" and "Save
// and close", and a profile switch ("Stay in editor after saving") decided
// whether the first one closed the window. The pair read as two save buttons
// doing the same thing, so the second button and the switch were removed.
//
// The editors are React components out of reach of the PHP harness, so the
// wiring is read from the source.
//
// Run: php tests/editor_single_save_button_test.php

$root = dirname(__DIR__);
$src = $root . '/frontend/src';

$ok = true;
$check = static function (bool $cond, string $message) use (&$ok): void {
    echo ($cond ? "✓ " : "FAILED: ") . $message . "\n";
    if (!$cond) {
        $ok = false;
    }
};

$editors = ['PwaEditor', 'CampaignEditor', 'OfferEditor', 'LandingEditor', 'TrafficSourceEditor'];
foreach ($editors as $editor) {
    $file = $src . '/components/' . $editor . '.jsx';
    $code = @file_get_contents($file);
    $check(is_string($code) && $code !== '', $editor . '.jsx is readable');
    if (!is_string($code) || $code === '') {
        continue;
    }

    $check(strpos($code, 'saveAndClose') === false, "$editor: no \"Save and close\" button");
    $check(strpos($code, 'editorPreferences') === false && strpos($code, 'StayInEditorAfterSave') === false,
        "$editor: no stay-after-save preference");
    $check(preg_match('/(handleSave|handleSubmit)\((true|false)\)/', $code) !== 1 && strpos($code, 'forceClose') === false,
        "$editor: the save handler takes no \"close afterwards\" flag");
    $check(substr_count($code, 'setSaveSuccess(true)') === 1, "$editor: exactly one save success flash");

    // The flash ends by itself; nothing closes the editor once it has saved.
    $flash = [];
    preg_match('/setSaveSuccess\(true\);\s*setTimeout\((.*?1000\));/s', $code, $flash);
    $check(isset($flash[1]) && strpos($flash[1], 'onClose') === false && strpos($flash[1], 'closeEditor') === false,
        "$editor: the save flash does not close the editor");
}

$profile = (string) @file_get_contents($src . '/components/ProfileSettings.jsx');
$check(strpos($profile, 'stayInEditor') === false && strpos($profile, 'StayInEditor') === false,
    'the profile page has no "Stay in editor after saving" switch');
$check(!file_exists($src . '/utils/editorPreferences.js'),
    'the stay-after-save helper module is gone');

foreach (['de', 'en', 'es', 'fr', 'ko', 'ru', 'uk', 'vi', 'zh', 'pt', 'tr'] as $locale) {
    $strings = (string) @file_get_contents($src . '/locales/' . $locale . '.js');
    $check($strings !== '' && strpos($strings, 'saveAndClose') === false
        && strpos($strings, 'stayInEditor') === false,
        "locale $locale carries neither the button label nor the switch text");
}

if (!$ok) {
    exit(1);
}
echo "\nSingle save button wiring OK.\n";
