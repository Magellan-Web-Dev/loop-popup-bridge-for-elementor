<?php
/**
 * Minimal WordPress + ACF doubles, enough to exercise the payload layer off-site.
 *
 * These are deliberately NOT a WordPress test suite. The classes under test touch
 * a small, stable surface of WordPress and ACF, and standing that surface up by
 * hand means the regression suite runs anywhere PHP does — no database, no Local
 * site running, no network. What it buys is the ability to assert on the exact
 * shape of a payload, which is the thing that regresses.
 *
 * The escaping doubles approximate WordPress rather than reproduce it: they are
 * here so a value's TYPE and PRESENCE can be asserted, not to prove that kses is
 * correct. Anything that depends on real kses behaviour belongs in a live test.
 */

// phpcs:ignoreFile

define('ABSPATH', __DIR__ . '/');
define('LPB_VERSION', 'test');
define('WEEK_IN_SECONDS', 604800);

// ── Fixture state ─────────────────────────────────────────────────────────────

final class WP_Test_State
{
    /** @var array<int, WP_Post> */
    public static array $posts = [];

    /** @var array<int, array<string, mixed>> */
    public static array $meta = [];

    /** @var array<string, object> */
    public static array $post_types = [];

    /** @var array<int, string[]> */
    public static array $categories = [];

    /** @var array<int, int> */
    public static array $thumbnails = [];

    /** @var array<int, bool> */
    public static array $password_required = [];

    /** ACF field groups: list of ['key','title','location'=>…,'post_types'=>[],'fields'=>[]] */
    public static array $acf_groups = [];

    /** @var array<int, array<string, mixed>> ACF values, by post then field name. */
    public static array $acf_values = [];

    public static bool $acf_active = true;

    public static array $filters = [];

    public static function reset(): void
    {
        self::$posts = [];
        self::$meta = [];
        self::$post_types = ['post' => (object) ['public' => true, 'labels' => (object) ['singular_name' => 'Post']]];
        self::$categories = [];
        self::$thumbnails = [];
        self::$password_required = [];
        self::$acf_groups = [];
        self::$acf_values = [];
        self::$acf_active = true;
        self::$filters = [];

        self::clear_plugin_caches();
    }

    /**
     * Drops FieldRegistry's per-request memos.
     *
     * Needed between tests, and again inside a test that changes the fixture after
     * something has already read it — the memos are correct for one request and
     * these fixtures rewrite the world mid-flight.
     */
    public static function clear_plugin_caches(): void
    {
        foreach (['acf_field_data_cache', 'post_meta_keys_cache', 'acf_top_level_names_cache'] as $prop) {
            // No setAccessible(): it is a no-op from PHP 8.1, which is this
            // plugin's floor, and deprecated from 8.5.
            $ref = new ReflectionProperty(\LoopPopupBridge\Support\FieldRegistry::class, $prop);
            $ref->setValue(null, 'post_meta_keys_cache' === $prop ? [] : null);
        }
    }
}

// ── WordPress object doubles ──────────────────────────────────────────────────

class WP_Post
{
    public int $ID = 0;
    public string $post_title = '';
    public string $post_excerpt = '';
    public string $post_content = '';
    public string $post_status = 'publish';
    public string $post_type = 'post';
    public string $post_date = '2026-01-01 00:00:00';
    public string $post_modified = '2026-01-02 00:00:00';

    public function __construct(array $props = [])
    {
        foreach ($props as $k => $v) {
            $this->$k = $v;
        }
    }
}

class WP_Term
{
    public int $term_id = 0;
    public string $name = '';
    public string $slug = '';
    public string $taxonomy = '';

    public function __construct(int $id, string $name, string $slug, string $taxonomy)
    {
        $this->term_id  = $id;
        $this->name     = $name;
        $this->slug     = $slug;
        $this->taxonomy = $taxonomy;
    }
}

class WP_User
{
    public int $ID = 0;
    public string $display_name = '';
    public string $user_email = '';

    public function __construct(int $id, string $name, string $email)
    {
        $this->ID           = $id;
        $this->display_name = $name;
        $this->user_email   = $email;
    }
}

class WP_Error
{
    public function __construct(
        public string $code = '',
        public string $message = '',
        public array $data = []
    ) {
    }

    public function get_error_code(): string
    {
        return $this->code;
    }
}

// ── Hooks ─────────────────────────────────────────────────────────────────────

function add_filter(string $hook, callable $cb, int $priority = 10, int $accepted_args = 1): void
{
    WP_Test_State::$filters[$hook][] = ['cb' => $cb, 'priority' => $priority, 'args' => $accepted_args];
    usort(WP_Test_State::$filters[$hook], static fn($a, $b) => $a['priority'] <=> $b['priority']);
}

function apply_filters($hook, $value, ...$args)
{
    foreach (WP_Test_State::$filters[$hook] ?? [] as $entry) {
        $passed = array_slice(array_merge([$value], $args), 0, max(1, $entry['args']));
        $value  = ($entry['cb'])(...$passed);
    }

    return $value;
}

function do_action($hook, ...$args): void
{
}

function add_action($hook, $cb, $priority = 10, $args = 1): void
{
}

// ── Escaping / sanitising doubles ─────────────────────────────────────────────

function sanitize_key($key)
{
    return preg_replace('/[^a-z0-9_\-]/', '', strtolower((string) $key));
}

function esc_html($text)
{
    return htmlspecialchars((string) $text, ENT_QUOTES, 'UTF-8');
}

function esc_attr($text)
{
    return htmlspecialchars((string) $text, ENT_QUOTES, 'UTF-8');
}

function esc_url($url)
{
    return str_replace(['"', "'", '<', '>'], '', (string) $url);
}

/**
 * Stand-in for wp_kses_post: strips the tags kses would never allow and the
 * attribute family it always drops. Not a reimplementation — see the file header.
 */
function wp_kses_post($text)
{
    $text = (string) $text;
    $text = preg_replace('#<(script|style)\b[^>]*>.*?</\1>#is', '', $text);
    $text = preg_replace('/\son\w+\s*=\s*("[^"]*"|\'[^\']*\'|[^\s>]+)/i', '', $text);

    return $text;
}

function esc_html__($text, $domain = null)
{
    return esc_html($text);
}

function __($text, $domain = null)
{
    return $text;
}

function absint($n)
{
    return abs((int) $n);
}

function add_query_arg(...$args)
{
    return (string) end($args);
}

// ── Post / meta doubles ───────────────────────────────────────────────────────

function get_post($id = 0)
{
    if ($id instanceof WP_Post) {
        return $id;
    }

    return WP_Test_State::$posts[(int) $id] ?? null;
}

function get_post_type($id)
{
    $post = get_post($id);

    return $post ? $post->post_type : false;
}

function get_post_type_object($type)
{
    return WP_Test_State::$post_types[$type] ?? null;
}

function post_password_required($post)
{
    $id = $post instanceof WP_Post ? $post->ID : (int) $post;

    return !empty(WP_Test_State::$password_required[$id]);
}

function get_the_title($post)
{
    $post = get_post($post);

    return $post ? $post->post_title : '';
}

function get_the_excerpt($post)
{
    $post = get_post($post);

    return $post ? $post->post_excerpt : '';
}

function get_permalink($post)
{
    $post = get_post($post);

    return $post ? 'https://example.test/?p=' . $post->ID : false;
}

function get_the_date($format, $post)
{
    $post = get_post($post);

    return $post ? substr($post->post_date, 0, 10) : '';
}

function get_the_modified_date($format, $post)
{
    $post = get_post($post);

    return $post ? substr($post->post_modified, 0, 10) : '';
}

function get_the_terms($post, $taxonomy)
{
    $id = $post instanceof WP_Post ? $post->ID : (int) $post;

    if ('category' !== $taxonomy || empty(WP_Test_State::$categories[$id])) {
        return false;
    }

    $terms = [];
    foreach (WP_Test_State::$categories[$id] as $i => $name) {
        $terms[] = new WP_Term($i + 1, $name, sanitize_key($name), 'category');
    }

    return $terms;
}

function get_term_link($term)
{
    return 'https://example.test/term/' . ($term instanceof WP_Term ? $term->slug : (string) $term);
}

function get_post_thumbnail_id($post_id)
{
    return WP_Test_State::$thumbnails[(int) $post_id] ?? 0;
}

function wp_get_attachment_image_src($id, $size)
{
    return $id ? ['https://example.test/img/' . $id . '.jpg', 800, 600] : false;
}

function get_post_meta($post_id, $key = '', $single = false)
{
    $all = WP_Test_State::$meta[(int) $post_id] ?? [];

    if ('' === $key) {
        return $all;
    }

    $value = $all[$key] ?? '';

    return $single ? $value : [$value];
}

function get_post_field($field, $post_id)
{
    $post = get_post($post_id);

    return $post && isset($post->$field) ? $post->$field : '';
}

function setup_postdata($post)
{
    return true;
}

function wp_reset_postdata(): void
{
}

function get_transient($key)
{
    return false;
}

function set_transient($key, $value, $ttl = 0): bool
{
    return true;
}

function wp_json_encode($data, $flags = 0, $depth = 512)
{
    return json_encode($data, $flags, $depth);
}

// ── ACF doubles ───────────────────────────────────────────────────────────────

function acf_get_field_groups($args = [])
{
    if (!WP_Test_State::$acf_active) {
        return [];
    }

    $groups = WP_Test_State::$acf_groups;

    // Location matching: the only rule the fixtures use is post_type ==.
    if (isset($args['post_id'])) {
        $post = get_post((int) $args['post_id']);
        $type = $post ? $post->post_type : '';

        $groups = array_values(array_filter(
            $groups,
            static fn(array $g): bool => in_array($type, $g['post_types'] ?? [], true)
        ));
    }

    return $groups;
}

function acf_get_fields($group)
{
    return WP_Test_State::$acf_active ? ($group['fields'] ?? []) : [];
}

function get_field($selector, $post_id = false, $format = true)
{
    if (!WP_Test_State::$acf_active) {
        return null;
    }

    return WP_Test_State::$acf_values[(int) $post_id][$selector] ?? null;
}

/**
 * Mirrors the real get_field_objects closely enough for the suite: it reports the
 * top-level fields ACF has a stored value for on the post, and — like ACF — never
 * reports the per-row meta a repeater writes for its sub-fields.
 */
function get_field_objects($post_id = false, $format_value = true, $load_value = true)
{
    if (!WP_Test_State::$acf_active) {
        return false;
    }

    $values = WP_Test_State::$acf_values[(int) $post_id] ?? [];

    if (empty($values)) {
        return false;
    }

    $objects = [];
    foreach ($values as $name => $value) {
        $objects[$name] = ['name' => $name, 'value' => $load_value ? $value : null];
    }

    return $objects;
}

// ── Plugin autoload ───────────────────────────────────────────────────────────

spl_autoload_register(static function (string $class): void {
    $prefix = 'LoopPopupBridge\\';

    if (!str_starts_with($class, $prefix)) {
        return;
    }

    $path = dirname(__DIR__) . '/src/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';

    if (is_readable($path)) {
        require_once $path;
    }
});
