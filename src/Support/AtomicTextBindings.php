<?php

declare(strict_types=1);

namespace LoopPopupBridge\Support;

if (!defined('ABSPATH')) exit;

/**
 * Carries Clicked Post Field spans through Elementor's atomic HTML sanitiser.
 *
 * Why this exists: an atomic widget passes every resolved string for an
 * Html_Prop_Type prop — the e-heading title, e-paragraph text and e-button text —
 * through Html_Prop_Type::sanitize_allowed_html(), a wp_kses() call whose
 * allowlist keeps no attributes on <span>. That runs right after the dynamic tag
 * renders, so the binding reached the template as a bare <span> and the frontend
 * never found it. The allowlist is passed to wp_kses() as an array, so the
 * wp_kses_allowed_html filter never sees it; there is no supported way to widen it.
 *
 * So while a bound atomic widget renders, ClickedPostFieldTag emits an inert
 * token instead of its span — lowercase letters and digits, which kses, entity
 * normalisation and every Twig escaper pass through untouched — and
 * FrontendManager buffers the widget's output. When the widget finishes,
 * close_capture() swaps each token back for the real span.
 *
 * Tokens only exist between open_capture() and close_capture(). Outside a
 * capture the tag renders its span directly, exactly as it always has, so the
 * classic widget path, REST, the editor and markdown rendering never see one.
 */
final class AtomicTextBindings
{
    /**
     * Every token starts with this. Also the cheap pre-check before restoring.
     *
     * @var string
     */
    private const TOKEN_PREFIX = 'lpbtok';

    /**
     * Number of captures currently open. Captures nest when a bound widget's
     * render triggers another bound widget's render.
     */
    private static int $depth = 0;

    /**
     * Token → what to put back for it.
     *
     * @var array<string, array{html: string, fallback: string}>
     */
    private static array $tokens = [];

    /**
     * Starts a capture. Must be paired with close_capture().
     */
    public static function open_capture(): void
    {
        self::$depth++;
    }

    /**
     * True while a bound atomic widget's output is being buffered.
     */
    public static function is_capturing(): bool
    {
        return self::$depth > 0;
    }

    /**
     * Registers a rendered span and returns the token that stands in for it.
     *
     * @param string $html     The span exactly as the classic path renders it.
     * @param string $fallback Plain-text fallback, used where markup cannot go.
     */
    public static function tokenize(string $html, string $fallback): string
    {
        $token = self::TOKEN_PREFIX . bin2hex(random_bytes(8));

        self::$tokens[$token] = ['html' => $html, 'fallback' => $fallback];

        return $token;
    }

    /**
     * Ends a capture and returns its buffered HTML with every token restored.
     *
     * Entries are kept until the outermost capture closes, because a token
     * registered by an outer widget can surface inside an inner one's buffer.
     */
    public static function close_capture(string $html): string
    {
        $restored = self::restore($html);

        self::$depth = max(0, self::$depth - 1);

        if (0 === self::$depth) {
            self::$tokens = [];
        }

        return $restored;
    }

    /**
     * Swaps tokens back according to where each one landed.
     *
     *  - Text: the span itself, which is the whole point.
     *  - Inside a tag (the tag was bound to an attribute-style prop such as a
     *    link or a placeholder): the fallback, attribute-escaped. A span there
     *    would break the markup.
     *  - Inside <textarea>, <title>, <script> or <style>: the fallback, HTML-
     *    escaped. Those elements hold raw text, so a span would show up as
     *    literal markup.
     */
    private static function restore(string $html): string
    {
        if (empty(self::$tokens) || false === strpos($html, self::TOKEN_PREFIX)) {
            return $html;
        }

        $as_markup    = [];
        $as_text      = [];
        $as_attribute = [];

        foreach (self::$tokens as $token => $binding) {
            $as_markup[$token]    = $binding['html'];
            $as_text[$token]      = esc_html($binding['fallback']);
            $as_attribute[$token] = self::escape_attribute($binding['fallback']);
        }

        // Without PREG_SPLIT_NO_EMPTY the parts alternate text, tag, text, …, so
        // every odd index is a tag.
        $parts = preg_split('/(<[^>]*>)/', $html, -1, PREG_SPLIT_DELIM_CAPTURE);

        if (false === $parts) {
            return strtr($html, $as_attribute);
        }

        $raw_text_element = null;

        foreach ($parts as $i => $part) {
            if ('' === $part) {
                continue;
            }

            if (0 === $i % 2) {
                $parts[$i] = strtr($part, null === $raw_text_element ? $as_markup : $as_text);
                continue;
            }

            $parts[$i] = strtr($part, $as_attribute);

            if (null === $raw_text_element) {
                if (preg_match('/^<(textarea|title|script|style)[\s>\/]/i', $part, $match)) {
                    $raw_text_element = strtolower($match[1]);
                }
            } elseif (preg_match('#^</' . $raw_text_element . '[\s>]#i', $part)) {
                $raw_text_element = null;
            }
        }

        return implode('', $parts);
    }

    /**
     * esc_attr() covers a quoted value. Twig's html_attr strategy also lets a
     * value be printed unquoted — the atomic Text area writes placeholder=… that
     * way — where a bare space or = would end it, so those are encoded as well.
     */
    private static function escape_attribute(string $value): string
    {
        return strtr(esc_attr($value), [' ' => '&#32;', '=' => '&#61;', '`' => '&#96;']);
    }

    private function __construct()
    {
    }
}
