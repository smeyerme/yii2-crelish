<?php

namespace giantbits\crelish\components;

use Yii;

/**
 * Tells the parent window that a save in overlay mode went through.
 *
 * The save request remembers the saved record in the session (read once, then removed); the page that
 * follows the redirect renders a script that posts it to the embedding window
 * (the linked-records drawer), once.
 */
class OverlaySaveSignal
{
    public const SESSION_KEY = 'crelishOverlaySaved';

    public static function remember(string $ctype, string $uuid): void
    {
        Yii::$app->session->set(self::SESSION_KEY, ['ctype' => $ctype, 'uuid' => $uuid]);
    }

    /**
     * Returns the script for the remembered save, or '' when there is none.
     */
    public static function consumeScript(): string
    {
        $saved = Yii::$app->session->remove(self::SESSION_KEY);
        if (!is_array($saved) || !isset($saved['ctype'], $saved['uuid'])) {
            return '';
        }

        $flags = JSON_HEX_TAG | JSON_HEX_QUOT | JSON_HEX_AMP | JSON_HEX_APOS;
        $message = json_encode([
            'source' => 'crelish',
            'type' => 'saved',
            'ctype' => (string)$saved['ctype'],
            'uuid' => (string)$saved['uuid'],
        ], $flags);

        return '<script>if (window.parent !== window) { window.parent.postMessage(' . $message
            . ', window.location.origin); }</script>';
    }
}
