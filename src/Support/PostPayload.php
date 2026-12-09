<?php

declare(strict_types=1);

namespace LoopPopupBridge\Support;

if (!defined('ABSPATH')) exit;

/**
 * Builds the curated, sanitised payload the frontend uses to populate a popup.
 *
 * Two callers share this class, and that sharing is the point: the payload the
 * page renders inline at load time and the payload the REST endpoint returns for
 * an AJAX-inserted item must be byte-for-byte the same shape, run the same access
 * checks, and pass through the same sanitisers. Duplicating any of that would let
 * the two paths drift — a field escaped one way inline and another way over REST
 * is exactly the kind of divergence that only shows up in production.
 *
 * Access control lives here rather than in the REST layer for the same reason:
 * the inline path has no permission_callback, so the checks have to sit with the
 * payload itself to be unskippable.
 */
final class PostPayload
{
    /**
     * Every base field the payload can carry.
     *
     * `id`, `custom_meta`, `meta_keys_loaded` and `fields_loaded` are deliberately
     * absent: they are structural rather than content, and the frontend's cache
     * bookkeeping reads all four unconditionally.
     *
     * @var string[]
     */
    public const BASE_FIELDS = [
        'title',
        'excerpt',
        'content',
        'permalink',
        'featured_image',
        'featured_image_alt',
        'post_type',
        'date',
        'modified',
        'categories',
    ];

    /**
     * Recursion ceiling for meta sanitisation.
     *
     * ACF nests as deep as an author builds — a flexible-content layout holding a
     * repeater holding a group — and an object graph (a post object field whose
     * value resolves to something holding another object) can in principle cycle.
     * Sixteen is far past any real field tree and still a hard stop.
     *
     * @var int
     */
    private const MAX_META_DEPTH = 16;

    /**
     * Builds the payload for one post, or a WP_Error when it must not be exposed.
     *
     * Access checks, in order:
     *   1. Post exists.
     *   2. Post status is "publish".
     *   3. Post is not password-protected.
     *   4. Post type is publicly accessible.
     *
     * Custom fields are NOT driven by what the caller asks for. Every field that
     * belongs to the post is included (see FieldRegistry::get_post_meta_keys), so a
     * listener can read a value no popup displays. $requested_meta_keys only widens
     * that set, for a binding naming a key the post itself does not carry.
     *
     * @param  int           $post_id             Post to describe.
     * @param  string[]      $requested_meta_keys Extra meta keys the caller wants on top of
     *                                            the post's own, pre-allowlist.
     * @param  string[]|null $fields              Base fields to include; null means all of
     *                                            them. REST passes null so its response is
     *                                            always complete and can serve as the
     *                                            frontend's fallback for anything the
     *                                            inline payload left out.
     * @return array<string, mixed>|\WP_Error
     */
    public static function build(int $post_id, array $requested_meta_keys, ?array $fields = null): array|\WP_Error
    {
        $post = get_post($post_id);

        if (!($post instanceof \WP_Post)) {
            return new \WP_Error(
                'lpb_not_found',
                esc_html__('Post not found.', 'loop-popup-bridge'),
                ['status' => 404]
            );
        }

        if ('publish' !== $post->post_status) {
            return new \WP_Error(
                'lpb_not_published',
                esc_html__('Post is not publicly available.', 'loop-popup-bridge'),
                ['status' => 403]
            );
        }

        if (post_password_required($post)) {
            return new \WP_Error(
                'lpb_password_required',
                esc_html__('Post is password-protected.', 'loop-popup-bridge'),
                ['status' => 403]
            );
        }

        $post_type = get_post_type_object($post->post_type);
        if (null === $post_type || !$post_type->public) {
            return new \WP_Error(
                'lpb_private_type',
                esc_html__('Post type is not publicly accessible.', 'loop-popup-bridge'),
                ['status' => 403]
            );
        }

        $requested_meta_keys = array_values(array_unique(array_filter(
            array_map('sanitize_key', $requested_meta_keys)
        )));

        $meta_keys = self::resolve_meta_keys($post_id, $requested_meta_keys);
        $fields    = self::resolve_fields($fields);

        $data = ['id' => $post->ID];

        // Built per requested field rather than all at once: `content` is by far the
        // most expensive one — it runs the whole the_content filter chain, which on
        // an Elementor post means rendering a document — so a caller that does not
        // want it must not pay for it.
        foreach ($fields as $field) {
            $data[$field] = match ($field) {
                'title'              => wp_kses_post(get_the_title($post)),
                'excerpt'            => wp_kses_post(get_the_excerpt($post)),
                'content'            => wp_kses_post(self::render_content($post)),
                'permalink'          => esc_url((string) get_permalink($post)),
                'featured_image'     => self::get_featured_image_url($post->ID),
                'featured_image_alt' => self::get_featured_image_alt($post->ID),
                'post_type'          => sanitize_key($post->post_type),
                'date'               => esc_html((string) get_the_date('', $post)),
                'modified'           => esc_html((string) get_the_modified_date('', $post)),
                'categories'         => self::get_category_names($post),
                default              => null,
            };
        }

        $data['custom_meta'] = self::get_meta($post->ID, $meta_keys);

        // Every key this payload settles, which is the post's own fields plus
        // whatever the caller asked for — including keys that did NOT survive the
        // allowlist. The frontend uses this to tell "loaded and empty" from "never
        // requested" (see isUnloadedMetaBinding in loop-popup-bridge.js): a key that
        // can never arrive because it is not allowlisted still counts as resolved, so
        // the binding renders its configured fallback instead of waiting forever.
        $data['meta_keys_loaded'] = array_values(array_unique(
            array_merge($requested_meta_keys, $meta_keys)
        ));

        // The same answer for base fields. The inline payload can be trimmed through
        // lpb_preload_fields, so the frontend cannot assume a page-rendered entry is
        // complete; this is how it tells a trimmed entry from a complete one without
        // guessing from which keys happen to be present.
        $data['fields_loaded'] = $fields;

        return $data;
    }

    /**
     * Normalises the requested base-field list.
     *
     * Null means "everything". Unknown names are dropped rather than trusted, so a
     * typo from a caller or a filter cannot inject an unbuildable key, and the
     * result keeps BASE_FIELDS order regardless of what order it arrived in.
     *
     * @param  string[]|null $fields
     * @return string[]
     */
    private static function resolve_fields(?array $fields): array
    {
        if (null === $fields) {
            return self::BASE_FIELDS;
        }

        return array_values(array_intersect(self::BASE_FIELDS, $fields));
    }

    /**
     * Renders a post's content with that post actually in context.
     *
     * The context is the entire point. Elementor's the_content filter
     * (Frontend::apply_builder_in_content) resolves which document to render from
     * `get_the_ID()` and ignores the string it was handed, so filtering one post's
     * content while a different post is current returns *that* post's builder
     * output. In the REST context get_the_ID() is false and the mistake is
     * invisible; at wp_footer it is the page, and every entry in the payload came
     * back holding a copy of the whole page — 174 KB apiece, 23 times over on the
     * page that surfaced this.
     *
     * Restoring by re-running setup_postdata() on the previous post rather than
     * just reassigning $post matters too: setup_postdata() writes a whole set of
     * globals ($id, $authordata, $page, $pages, $multipage, $more, $numpages), and
     * leaving those pointing at a loop item would corrupt whatever renders next.
     */
    private static function render_content(\WP_Post $target): string
    {
        global $post;

        $previous = $post;

        $post = $target;
        setup_postdata($post);

        $rendered = (string) apply_filters('the_content', $target->post_content);

        $post = $previous;

        if ($previous instanceof \WP_Post) {
            setup_postdata($previous);
        } else {
            wp_reset_postdata();
        }

        return $rendered;
    }

    /**
     * Returns the names of the categories assigned to the post.
     *
     * Always a list, never false/null: a post type that does not use the
     * `category` taxonomy, or a post with no terms, yields []. Keeping the type
     * stable means a listener can call .join()/.includes() without guarding.
     *
     * @return string[]
     */
    private static function get_category_names(\WP_Post $post): array
    {
        $terms = get_the_terms($post, 'category');

        if (!is_array($terms)) {
            return [];
        }

        return array_values(array_map(
            static fn(\WP_Term $term): string => esc_html($term->name),
            $terms
        ));
    }

    /**
     * Returns the full-size URL of the post's featured image.
     *
     * Returns an empty string when no thumbnail is set or the attachment URL
     * cannot be resolved.
     */
    private static function get_featured_image_url(int $post_id): string
    {
        $thumb_id = (int) get_post_thumbnail_id($post_id);
        if ($thumb_id <= 0) {
            return '';
        }
        $src = wp_get_attachment_image_src($thumb_id, 'full');
        return $src ? esc_url($src[0]) : '';
    }

    /**
     * Returns the alt text stored on the post's featured image attachment.
     *
     * Returns an empty string when no thumbnail is set or the alt meta is empty.
     */
    private static function get_featured_image_alt(int $post_id): string
    {
        $thumb_id = (int) get_post_thumbnail_id($post_id);
        if ($thumb_id <= 0) {
            return '';
        }
        return esc_attr((string) get_post_meta($thumb_id, '_wp_attachment_image_alt', true));
    }

    /**
     * Resolves the custom field keys this payload will carry.
     *
     * The post's own keys come first and need no asking: every ACF field that
     * belongs to the post, plus the keys a site opted in through
     * `lpb_allowed_meta_keys`. That is what makes `custom_meta` complete for a
     * listener regardless of what any popup binds.
     *
     * Requested keys are then folded in, gated on the allowlist. They are no
     * longer the source of the payload — only a widening of it, for the case the
     * post cannot answer for itself: a binding naming an ACF field that belongs to
     * a different post type, say, which resolves to an empty value rather than
     * leaving the binding permanently unresolved on the frontend.
     *
     * Nothing here enumerates raw post meta, so internal WordPress and plugin keys
     * (`_edit_lock`, `_elementor_data`, …) are never exposed.
     *
     * Example (in a theme or plugin):
     *   add_filter('lpb_allowed_meta_keys', fn($keys) => [...$keys, 'event_date', 'ticket_url']);
     *
     * @param  string[] $requested  Extra keys requested by the caller.
     * @return string[]             Keys whose values will be read.
     */
    private static function resolve_meta_keys(int $post_id, array $requested): array
    {
        $keys = FieldRegistry::get_post_meta_keys($post_id);

        if (!empty($requested)) {
            $allowlist = FieldRegistry::get_allowed_meta_keys();

            if (!empty($allowlist)) {
                $keys = array_merge($keys, array_intersect($requested, $allowlist));
            }
        }

        return array_values(array_unique($keys));
    }

    /**
     * Retrieves and sanitises the value of each resolved meta key for a post.
     *
     * Only processes keys already verified by resolve_meta_keys().
     *
     * @param  string[] $keys  Resolved meta keys to fetch.
     * @return array<string, mixed>  Map of meta key to sanitised value.
     */
    private static function get_meta(int $post_id, array $keys): array
    {
        $result = [];
        foreach ($keys as $key) {
            $key          = sanitize_key($key);
            $result[$key] = self::sanitize_meta_value(self::get_meta_value($post_id, $key));
        }
        return $result;
    }

    /**
     * Retrieves an ACF-formatted value when available, otherwise raw post meta.
     *
     * The ACF call is skipped for a key ACF has never heard of. For those keys ACF
     * synthesises a pseudo-field and hands back the raw meta anyway, so the result
     * is unchanged — but the payload now reads every key a post carries rather than
     * the handful a popup binds, and doing that work per key for every manually
     * allowlisted key on every post is work with no answer in it.
     */
    private static function get_meta_value(int $post_id, string $key): mixed
    {
        if (function_exists('get_field') && FieldRegistry::is_acf_field($key)) {
            $acf_value = get_field($key, $post_id);

            if (null !== $acf_value && '' !== $acf_value) {
                return $acf_value;
            }
        }

        return get_post_meta($post_id, $key, true);
    }

    /**
     * Sanitizes scalar and common object/array meta values for public output.
     *
     * Strings are passed through wp_kses_post() so HTML markup (e.g. from ACF
     * wysiwyg or textarea fields) is preserved while unsafe tags are stripped.
     * Scalars keep their PHP type, so a number field stays a number in JS and a
     * true/false field stays a boolean — the frontend's "unknown is not empty"
     * rules depend on `false` and `0` surviving as themselves.
     *
     * Arrays recurse with their keys intact: that is what carries a repeater, a
     * group, a flexible-content layout, a Google Map, an image array, a
     * relationship list. Nested arrays are the normal case, not the exception.
     *
     * Objects are the case worth naming, because the previous version of this
     * method turned every one it did not recognise into an empty string — silent
     * data loss that only showed up once the payload stopped being driven by
     * bindings and started carrying every field a post has. The ACF return formats
     * that hand back an object are each given a shape here:
     *
     *   post_object / relationship (object) → WP_Post
     *   taxonomy (object)                   → WP_Term
     *   user (array) → nested, (object)     → WP_User
     *
     * Anything else that can describe itself (JsonSerializable, stdClass — ACF's
     * own return format for a few third-party field types) is unwrapped and
     * recursed. An object that is none of those still becomes '' rather than being
     * exploded with get_object_vars(), which would publish whatever internals it
     * happens to hold.
     *
     * @param int $depth Recursion depth; see MAX_META_DEPTH.
     */
    private static function sanitize_meta_value(mixed $value, int $depth = 0): mixed
    {
        if (is_string($value)) {
            return wp_kses_post($value);
        }

        if (is_int($value) || is_float($value) || is_bool($value) || null === $value) {
            return $value;
        }

        if ($depth >= self::MAX_META_DEPTH) {
            return '';
        }

        if ($value instanceof \WP_Post) {
            return [
                'id'        => $value->ID,
                'title'     => esc_html(get_the_title($value)),
                'permalink' => esc_url((string) get_permalink($value)),
            ];
        }

        if ($value instanceof \WP_Term) {
            $link = get_term_link($value);

            return [
                'id'        => (int) $value->term_id,
                'name'      => esc_html((string) $value->name),
                'slug'      => esc_html((string) $value->slug),
                'taxonomy'  => sanitize_key((string) $value->taxonomy),
                'permalink' => is_string($link) ? esc_url($link) : '',
            ];
        }

        if ($value instanceof \WP_User) {
            // Public-facing identity only. A user field must not become a way to
            // read an address or a login off the front end of the site.
            return [
                'id'           => (int) $value->ID,
                'display_name' => esc_html((string) $value->display_name),
            ];
        }

        if (is_array($value)) {
            $sanitized = [];

            foreach ($value as $key => $item) {
                $sanitized[$key] = self::sanitize_meta_value($item, $depth + 1);
            }

            return $sanitized;
        }

        if ($value instanceof \JsonSerializable) {
            return self::sanitize_meta_value($value->jsonSerialize(), $depth + 1);
        }

        if ($value instanceof \stdClass) {
            return self::sanitize_meta_value(get_object_vars($value), $depth + 1);
        }

        return '';
    }

    private function __construct()
    {
    }
}
