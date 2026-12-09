<?php
/**
 * Regression suite for the complete-payload behaviour.
 *
 * Run: php tests/run-tests.php
 *
 * The thing under test is a shape: what `custom_meta` contains, what it does NOT
 * contain, and what survives serialisation. Every case here is one a popup
 * binding used to decide and no longer does.
 */

// phpcs:ignoreFile

require __DIR__ . '/bootstrap.php';

use LoopPopupBridge\Support\FieldRegistry;
use LoopPopupBridge\Support\PostPayload;

// ── Tiny harness ──────────────────────────────────────────────────────────────

$passed = 0;
$failed = [];
$current = '';

function test(string $name, callable $body): void
{
    global $passed, $failed, $current;

    $current = $name;

    WP_Test_State::reset();

    try {
        $body();
        $passed++;
        echo "  \033[32m✓\033[0m {$name}\n";
    } catch (Throwable $e) {
        $failed[] = [$name, $e->getMessage()];
        echo "  \033[31m✗\033[0m {$name}\n      {$e->getMessage()}\n";
    }
}

function fail(string $message): never
{
    throw new RuntimeException($message);
}

function assert_true($value, string $message): void
{
    if (true !== $value) {
        fail($message . ' — got ' . var_export($value, true));
    }
}

function assert_same($expected, $actual, string $message): void
{
    if ($expected !== $actual) {
        fail($message . "\n      expected: " . var_export($expected, true)
            . "\n      actual:   " . var_export($actual, true));
    }
}

function assert_has_key(array $array, string $key, string $message): void
{
    if (!array_key_exists($key, $array)) {
        fail($message . ' — keys present: ' . implode(', ', array_keys($array)));
    }
}

function assert_lacks_key(array $array, string $key, string $message): void
{
    if (array_key_exists($key, $array)) {
        fail($message . ' — but it was present with ' . var_export($array[$key], true));
    }
}

// ── Fixtures ──────────────────────────────────────────────────────────────────

/**
 * The site this plugin was refactored for: an `events` post type whose ACF group
 * holds the external registration URL the listener needs, alongside fields a
 * popup does display.
 */
function fixture_event_site(): void
{
    WP_Test_State::$post_types['events'] = (object) [
        'public' => true,
        'labels' => (object) ['singular_name' => 'Event'],
    ];

    WP_Test_State::$posts[14223] = new WP_Post([
        'ID'           => 14223,
        'post_title'   => 'Retirement Planning Workshop',
        'post_excerpt' => 'An evening session.',
        'post_content' => '<p>Full body copy.</p>',
        'post_type'    => 'events',
    ]);

    WP_Test_State::$acf_groups[] = [
        'key'        => 'group_events',
        'title'      => 'Event Details',
        'post_types' => ['events'],
        'fields'     => [
            ['name' => 'event_date', 'label' => 'Event Date', 'type' => 'date_picker'],
            ['name' => 'external_registration_url_link', 'label' => 'External Registration URL', 'type' => 'url'],
            ['name' => 'presenter_email', 'label' => 'Presenter Email', 'type' => 'email'],
            ['name' => 'seats_remaining', 'label' => 'Seats Remaining', 'type' => 'number'],
            ['name' => 'is_virtual', 'label' => 'Virtual', 'type' => 'true_false'],
            [
                'name'       => 'agenda',
                'label'      => 'Agenda',
                'type'       => 'repeater',
                'sub_fields' => [
                    ['name' => 'start_time', 'label' => 'Start Time', 'type' => 'text'],
                    ['name' => 'topic', 'label' => 'Topic', 'type' => 'text'],
                ],
            ],
        ],
    ];

    WP_Test_State::$acf_values[14223] = [
        'event_date'                     => '2026-03-14',
        'external_registration_url_link' => 'https://tickets.example.test/evt/14223',
        'presenter_email'                => 'speaker@example.test',
        'seats_remaining'                => 0,
        'is_virtual'                     => false,
        'agenda'                         => [
            ['start_time' => '18:00', 'topic' => 'Doors open'],
            ['start_time' => '18:30', 'topic' => 'Presentation'],
        ],
    ];

    // Internal metadata that must never reach the payload.
    WP_Test_State::$meta[14223] = [
        '_edit_lock'                     => '1762800000:1',
        '_elementor_data'                => '[{"id":"abc"}]',
        '_thumbnail_id'                  => '99',
        'external_registration_url_link' => 'https://tickets.example.test/evt/14223',
    ];
}

// ── Requirement 1 & 2: everything the post has, bound or not ──────────────────

echo "\nComplete payload\n";

test('an ACF field no popup binds is in custom_meta (inline path, no meta keys requested)', function () {
    fixture_event_site();

    // [] is what the inline path passes when the page's popups bind nothing.
    $payload = PostPayload::build(14223, [], PostPayload::BASE_FIELDS);

    assert_true(is_array($payload), 'payload should build');
    assert_has_key(
        $payload['custom_meta'],
        'external_registration_url_link',
        'the field the listener reads must be present without any binding asking for it'
    );
    assert_same(
        'https://tickets.example.test/evt/14223',
        $payload['custom_meta']['external_registration_url_link'],
        'and must carry its value'
    );
});

test('the same field is in custom_meta on the REST path (fields = null)', function () {
    fixture_event_site();

    $payload = PostPayload::build(14223, []);

    assert_same(
        'https://tickets.example.test/evt/14223',
        $payload['custom_meta']['external_registration_url_link'],
        'REST and inline must agree'
    );
});

test('inline and REST payloads agree key-for-key', function () {
    fixture_event_site();

    $inline = PostPayload::build(14223, [], PostPayload::BASE_FIELDS);
    $rest   = PostPayload::build(14223, []);

    assert_same(array_keys($inline), array_keys($rest), 'top-level keys must match');
    assert_same(
        array_keys($inline['custom_meta']),
        array_keys($rest['custom_meta']),
        'custom_meta keys must match'
    );
});

test('every registered field of the post type is present, including unsaved ones', function () {
    fixture_event_site();

    // A second event with nothing filled in at all.
    WP_Test_State::$posts[14224] = new WP_Post([
        'ID' => 14224, 'post_title' => 'Empty Event', 'post_type' => 'events',
    ]);

    $payload = PostPayload::build(14224, []);

    foreach (['event_date', 'external_registration_url_link', 'presenter_email', 'agenda'] as $key) {
        assert_has_key($payload['custom_meta'], $key, "unsaved field {$key} must still be present");
    }

    assert_same(
        '',
        $payload['custom_meta']['external_registration_url_link'],
        'an unsaved field reads as empty, not missing — the payload shape is the same for every post of a type'
    );
});

test('every base field is built, content included', function () {
    fixture_event_site();

    $payload = PostPayload::build(14223, []);

    foreach (PostPayload::BASE_FIELDS as $field) {
        assert_has_key($payload, $field, "base field {$field} must be present");
    }

    assert_same('<p>Full body copy.</p>', $payload['content'], 'content must be the rendered body');
    assert_same(PostPayload::BASE_FIELDS, $payload['fields_loaded'], 'fields_loaded must list them');
});

// ── Requirement 4: types and nesting survive ──────────────────────────────────

echo "\nValue types and nesting\n";

test('scalar types are preserved (0, false, numbers stay themselves)', function () {
    fixture_event_site();

    $meta = PostPayload::build(14223, [])['custom_meta'];

    assert_same(0, $meta['seats_remaining'], 'a zero must stay an int zero, not become ""');
    assert_same(false, $meta['is_virtual'], 'an unchecked true/false must stay boolean false');
});

test('nested ACF structures keep their shape', function () {
    fixture_event_site();

    $agenda = PostPayload::build(14223, [])['custom_meta']['agenda'];

    assert_true(is_array($agenda), 'a repeater must stay an array');
    assert_same(2, count($agenda), 'both rows must survive');
    assert_same('Doors open', $agenda[0]['topic'], 'row values must survive');
    assert_same('18:30', $agenda[1]['start_time'], 'every row, every sub-field');
});

test('repeater sub-field names are not hoisted into custom_meta', function () {
    fixture_event_site();

    $meta = PostPayload::build(14223, [])['custom_meta'];

    assert_lacks_key($meta, 'start_time', 'a sub-field is reachable through its parent, not as a key of its own');
    assert_lacks_key($meta, 'topic', 'likewise');
});

test('deeply nested groups survive to the bottom', function () {
    fixture_event_site();

    WP_Test_State::$acf_groups[0]['fields'][] = [
        'name'       => 'venue',
        'label'      => 'Venue',
        'type'       => 'group',
        'sub_fields' => [['name' => 'address', 'label' => 'Address', 'type' => 'group']],
    ];
    WP_Test_State::$acf_values[14223]['venue'] = [
        'address' => ['street' => '1 Example Way', 'geo' => ['lat' => 39.1, 'lng' => -84.5]],
    ];

    $venue = PostPayload::build(14223, [])['custom_meta']['venue'];

    assert_same('1 Example Way', $venue['address']['street'], 'three levels down');
    assert_same(39.1, $venue['address']['geo']['lat'], 'floats keep their type four levels down');
});

test('object-returning field types are serialised rather than dropped', function () {
    fixture_event_site();

    WP_Test_State::$posts[500] = new WP_Post(['ID' => 500, 'post_title' => 'Related Post']);

    WP_Test_State::$acf_groups[0]['fields'][] = ['name' => 'related', 'type' => 'post_object'];
    WP_Test_State::$acf_groups[0]['fields'][] = ['name' => 'topic_term', 'type' => 'taxonomy'];
    WP_Test_State::$acf_groups[0]['fields'][] = ['name' => 'host', 'type' => 'user'];

    WP_Test_State::$acf_values[14223]['related']    = get_post(500);
    WP_Test_State::$acf_values[14223]['topic_term'] = new WP_Term(7, 'Retirement', 'retirement', 'topic');
    WP_Test_State::$acf_values[14223]['host']       = new WP_User(3, 'Dana Reed', 'dana@example.test');

    $meta = PostPayload::build(14223, [])['custom_meta'];

    assert_same(500, $meta['related']['id'], 'a post object keeps its existing {id,title,permalink} shape');
    assert_same('Related Post', $meta['related']['title'], 'and its title');

    assert_same('Retirement', $meta['topic_term']['name'], 'a WP_Term used to serialise to "" and be lost');
    assert_same('topic', $meta['topic_term']['taxonomy'], 'with its taxonomy');

    assert_same('Dana Reed', $meta['host']['display_name'], 'a WP_User used to serialise to "" and be lost');
    assert_same(
        ['id', 'display_name'],
        array_keys($meta['host']),
        'a user field must expose public identity only — never the address'
    );
});

test('a relationship list of objects survives as a list', function () {
    fixture_event_site();

    WP_Test_State::$posts[501] = new WP_Post(['ID' => 501, 'post_title' => 'A']);
    WP_Test_State::$posts[502] = new WP_Post(['ID' => 502, 'post_title' => 'B']);

    WP_Test_State::$acf_groups[0]['fields'][] = ['name' => 'speakers', 'type' => 'relationship'];
    WP_Test_State::$acf_values[14223]['speakers'] = [get_post(501), get_post(502)];

    $speakers = PostPayload::build(14223, [])['custom_meta']['speakers'];

    assert_same(2, count($speakers), 'both entries');
    assert_same('B', $speakers[1]['title'], 'each entry serialised');
});

test('HTML in a wysiwyg value is kept and script is stripped', function () {
    fixture_event_site();

    WP_Test_State::$acf_groups[0]['fields'][] = ['name' => 'details', 'type' => 'wysiwyg'];
    WP_Test_State::$acf_values[14223]['details'] = '<p>Keep <strong>this</strong></p><script>alert(1)</script>';

    $details = PostPayload::build(14223, [])['custom_meta']['details'];

    assert_true(str_contains($details, '<strong>this</strong>'), 'markup must survive');
    assert_true(!str_contains($details, 'alert(1)'), 'script must not');
});

test('an object the sanitiser cannot describe does not leak its internals', function () {
    fixture_event_site();

    WP_Test_State::$acf_groups[0]['fields'][] = ['name' => 'odd', 'type' => 'text'];
    WP_Test_State::$acf_values[14223]['odd'] = new class {
        public string $secret = 'do-not-publish';
    };

    assert_same('', PostPayload::build(14223, [])['custom_meta']['odd'], 'unknown objects stay ""');
});

test('a JsonSerializable value is unwrapped', function () {
    fixture_event_site();

    WP_Test_State::$acf_groups[0]['fields'][] = ['name' => 'range', 'type' => 'text'];
    WP_Test_State::$acf_values[14223]['range'] = new class implements JsonSerializable {
        public function jsonSerialize(): mixed
        {
            return ['from' => 1, 'to' => 9];
        }
    };

    assert_same(['from' => 1, 'to' => 9], PostPayload::build(14223, [])['custom_meta']['range'], 'unwrapped');
});

// ── Requirement 5: allowlist, and nothing beyond it ───────────────────────────

echo "\nAllowlist boundaries\n";

test('internal WordPress and plugin meta never appears', function () {
    fixture_event_site();

    $meta = PostPayload::build(14223, [])['custom_meta'];

    foreach (['_edit_lock', '_elementor_data', '_thumbnail_id'] as $key) {
        assert_lacks_key($meta, $key, "internal key {$key} must never be exposed");
    }
});

test('a requested key that is not allowlisted is refused a value but counts as resolved', function () {
    fixture_event_site();

    $payload = PostPayload::build(14223, ['_elementor_data', 'made_up_key']);

    assert_lacks_key($payload['custom_meta'], '_elementor_data', 'asking does not make it allowed');
    assert_lacks_key($payload['custom_meta'], 'made_up_key', 'nor does asking for an unknown key');

    assert_true(
        in_array('made_up_key', $payload['meta_keys_loaded'], true),
        'but it must be reported resolved, or the frontend refetches it forever instead of rendering the fallback'
    );
});

test('a non-ACF key opted in through lpb_allowed_meta_keys is included for every post', function () {
    fixture_event_site();

    WP_Test_State::$meta[14223]['legacy_ticket_url'] = 'https://legacy.example.test/t/1';

    add_filter('lpb_allowed_meta_keys', static fn(array $keys): array => [...$keys, 'legacy_ticket_url']);

    $meta = PostPayload::build(14223, [])['custom_meta'];

    assert_same(
        'https://legacy.example.test/t/1',
        $meta['legacy_ticket_url'],
        'an explicit opt-in is included without any binding naming it'
    );
});

test('lpb_post_meta_keys can trim the per-post set', function () {
    fixture_event_site();

    add_filter(
        'lpb_post_meta_keys',
        static fn(array $keys): array => array_values(array_diff($keys, ['agenda'])),
        10,
        2
    );

    $meta = PostPayload::build(14223, [])['custom_meta'];

    assert_lacks_key($meta, 'agenda', 'a site must be able to drop a heavy field it does not need');
    assert_has_key($meta, 'event_date', 'without affecting the rest');
});

// ── Bookkeeping ───────────────────────────────────────────────────────────────

echo "\nCache bookkeeping\n";

test('meta_keys_loaded covers the post\'s own fields plus what was requested', function () {
    fixture_event_site();

    $payload = PostPayload::build(14223, ['some_other_popup_key']);

    foreach (['event_date', 'external_registration_url_link', 'agenda'] as $key) {
        assert_true(
            in_array($key, $payload['meta_keys_loaded'], true),
            "{$key} must be reported loaded so the frontend treats it as resolved"
        );
    }

    assert_true(
        in_array('some_other_popup_key', $payload['meta_keys_loaded'], true),
        'a requested key must be reported loaded even when it resolved to nothing'
    );
});

test('meta_keys_loaded is a superset of custom_meta keys', function () {
    fixture_event_site();

    $payload = PostPayload::build(14223, ['made_up_key']);

    $missing = array_diff(array_keys($payload['custom_meta']), $payload['meta_keys_loaded']);

    assert_same([], array_values($missing), 'every key with a value must be reported loaded');
});

test('fields_loaded reports exactly the base fields that were built', function () {
    fixture_event_site();

    $payload = PostPayload::build(14223, [], ['title', 'permalink']);

    assert_same(['title', 'permalink'], $payload['fields_loaded'], 'a trimmed payload says so');
    assert_lacks_key($payload, 'content', 'and does not carry what it did not build');
    assert_has_key($payload, 'custom_meta', 'custom_meta is structural and always present');
});

test('an unknown field name cannot be injected through the fields list', function () {
    fixture_event_site();

    $payload = PostPayload::build(14223, [], ['title', 'post_password', 'nonsense']);

    assert_same(['title'], $payload['fields_loaded'], 'only known base fields survive');
    assert_lacks_key($payload, 'post_password', 'an unknown name is dropped, not built');
});

// ── Posts without ACF ─────────────────────────────────────────────────────────

echo "\nDegenerate cases\n";

test('a post whose type has no ACF group gets an empty custom_meta', function () {
    fixture_event_site();

    WP_Test_State::$posts[9] = new WP_Post(['ID' => 9, 'post_title' => 'Plain', 'post_type' => 'post']);

    $payload = PostPayload::build(9, []);

    assert_same([], $payload['custom_meta'], 'empty, not missing');
    assert_same([], $payload['meta_keys_loaded'], 'and nothing claimed as loaded');
});

test('ACF being inactive degrades to an empty custom_meta rather than an error', function () {
    fixture_event_site();

    WP_Test_State::$acf_active = false;
    WP_Test_State::clear_plugin_caches();

    $payload = PostPayload::build(14223, []);

    assert_same([], $payload['custom_meta'], 'no ACF, no custom fields');
    assert_same('Retirement Planning Workshop', $payload['title'], 'base fields still build');
});

test('categories is always a list', function () {
    fixture_event_site();

    assert_same([], PostPayload::build(14223, [])['categories'], 'no terms means []');

    WP_Test_State::$categories[14223] = ['News', 'Events'];
    WP_Test_State::clear_plugin_caches();

    assert_same(['News', 'Events'], PostPayload::build(14223, [])['categories'], 'names, in order');
});

// ── Requirement 9: access checks unchanged ────────────────────────────────────

echo "\nAccess control\n";

test('a draft is refused', function () {
    fixture_event_site();
    WP_Test_State::$posts[14223]->post_status = 'draft';

    $result = PostPayload::build(14223, []);

    assert_true($result instanceof WP_Error, 'must be an error');
    assert_same('lpb_not_published', $result->get_error_code(), 'with the right code');
});

test('a password-protected post is refused', function () {
    fixture_event_site();
    WP_Test_State::$password_required[14223] = true;

    $result = PostPayload::build(14223, []);

    assert_true($result instanceof WP_Error, 'must be an error');
    assert_same('lpb_password_required', $result->get_error_code(), 'with the right code');
});

test('a non-public post type is refused', function () {
    fixture_event_site();
    WP_Test_State::$post_types['events']->public = false;

    $result = PostPayload::build(14223, []);

    assert_true($result instanceof WP_Error, 'must be an error');
    assert_same('lpb_private_type', $result->get_error_code(), 'with the right code');
});

test('a missing post is refused before anything is read', function () {
    fixture_event_site();

    $result = PostPayload::build(999999, ['external_registration_url_link']);

    assert_true($result instanceof WP_Error, 'must be an error');
    assert_same('lpb_not_found', $result->get_error_code(), 'with the right code');
});

test('a refused post leaks nothing through the error', function () {
    fixture_event_site();
    WP_Test_State::$posts[14223]->post_status = 'private';

    $result = PostPayload::build(14223, []);

    assert_true(
        !str_contains($result->message, 'tickets.example.test'),
        'the error message must not carry field values'
    );
});

// ── FieldRegistry directly ────────────────────────────────────────────────────

echo "\nFieldRegistry\n";

test('get_post_meta_keys returns top-level ACF names only', function () {
    fixture_event_site();

    $keys = FieldRegistry::get_post_meta_keys(14223);

    sort($keys);
    assert_same(
        ['agenda', 'event_date', 'external_registration_url_link', 'is_virtual', 'presenter_email', 'seats_remaining'],
        $keys,
        'the post type\'s own fields, no sub-fields, no internals'
    );
});

test('get_post_meta_keys is scoped to the post, not the site', function () {
    fixture_event_site();

    WP_Test_State::$acf_groups[] = [
        'key' => 'group_team', 'title' => 'Team', 'post_types' => ['team_member'],
        'fields' => [['name' => 'job_title', 'type' => 'text']],
    ];

    assert_true(
        !in_array('job_title', FieldRegistry::get_post_meta_keys(14223), true),
        'a field group that does not apply to this post must not contribute keys'
    );
});

test('a stored value whose group no longer matches is still returned', function () {
    fixture_event_site();

    // Field group retargeted away from `events` after the value was saved.
    WP_Test_State::$acf_groups[0]['post_types'] = ['something_else'];

    assert_true(
        in_array('external_registration_url_link', FieldRegistry::get_post_meta_keys(14223), true),
        'the value is still on the post and still worth returning'
    );
});

test('is_acf_field distinguishes registered fields from arbitrary keys', function () {
    fixture_event_site();

    assert_true(FieldRegistry::is_acf_field('external_registration_url_link'), 'registered');
    assert_same(false, FieldRegistry::is_acf_field('_edit_lock'), 'not registered');
});

// ── Summary ───────────────────────────────────────────────────────────────────

echo "\n";

if ($failed) {
    echo "\033[31m" . count($failed) . " failed\033[0m, {$passed} passed\n\n";
    foreach ($failed as [$name, $message]) {
        echo "  • {$name}\n    {$message}\n\n";
    }
    exit(1);
}

echo "\033[32mAll {$passed} tests passed.\033[0m\n\n";
exit(0);
