<?php
/**
 * Certificate date, the 3D-printed pangolin's serial number, and the NFC tag
 * records the editor writes into that pangolin. None of it is shown publicly.
 */

namespace Schrauger\DonorThankYou;

\defined('ABSPATH') || exit;

const META_CERTIFICATE_DATE = '_donor_certificate_date';
const META_HAS_PANGOLIN     = '_donor_has_pangolin';
const META_PANGOLIN_SERIAL  = '_donor_pangolin_serial';

const OPTION_NEXT_SERIAL  = 'donor_next_pangolin_serial';
const DEFAULT_NEXT_SERIAL = 35; // Serials 1 to 34 were written by hand before this existed.
const SERIAL_DIGITS       = 8;

/** A YYYY-MM-DD date that exists on the calendar, or '' for anything else. */
function clean_certificate_date($value): string {
    $value = \trim((string) $value);
    if (!\preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $value, $m)) {
        return '';
    }

    return \checkdate((int) $m[2], (int) $m[3], (int) $m[1]) ? $value : '';
}

function next_serial(): int {
    return \max(1, (int) \get_option(OPTION_NEXT_SERIAL, DEFAULT_NEXT_SERIAL));
}

function format_serial(int $serial): string {
    return $serial > 0 ? \str_pad((string) $serial, SERIAL_DIGITS, '0', \STR_PAD_LEFT) : '';
}

function pangolin_serial(int $post_id): int {
    return (int) \get_post_meta($post_id, META_PANGOLIN_SERIAL, true);
}

/**
 * Gives the message a serial the first time it has a pangolin. A serial, once
 * given, is never changed or reused, even if the pangolin flag is cleared.
 *
 * @return int|\WP_Error The serial.
 */
function ensure_pangolin_serial(int $post_id) {
    $existing = pangolin_serial($post_id);
    if ($existing > 0) {
        return $existing;
    }

    return with_lock('pangolin-serial', 15, static function () use ($post_id) {
        $existing = pangolin_serial($post_id);
        if ($existing > 0) {
            return $existing;
        }

        // Skip any number already taken, so a lowered setting cannot cause a duplicate.
        $serial = next_serial();
        while (find_message_by_meta(META_PANGOLIN_SERIAL, (string) $serial, \array_keys(\get_post_stati()))) {
            $serial++;
        }

        \update_post_meta($post_id, META_PANGOLIN_SERIAL, $serial);
        \update_option(OPTION_NEXT_SERIAL, $serial + 1, false);

        return $serial;
    });
}

/**
 * Applies a certificate date and/or pangolin flag. Null leaves that value as it is.
 *
 * @return true|\WP_Error
 */
function apply_pangolin_details(int $post_id, ?string $certificate_date, ?bool $has_pangolin) {
    if (null !== $certificate_date) {
        if ('' === $certificate_date) {
            \delete_post_meta($post_id, META_CERTIFICATE_DATE);
        } else {
            \update_post_meta($post_id, META_CERTIFICATE_DATE, $certificate_date);
        }
    }

    if (null !== $has_pangolin) {
        \update_post_meta($post_id, META_HAS_PANGOLIN, $has_pangolin ? '1' : '0');
    }

    if ('1' === (string) \get_post_meta($post_id, META_HAS_PANGOLIN, true)) {
        $serial = ensure_pangolin_serial($post_id);
        if (\is_wp_error($serial)) {
            return $serial;
        }
    }

    return true;
}

/**
 * Reads certificate_date and pangolin from an API request.
 *
 * @return array{0: ?string, 1: ?bool}|\WP_Error
 */
function pangolin_params(\WP_REST_Request $request) {
    $date = null;
    if ($request->has_param('certificate_date')) {
        $raw  = (string) $request->get_param('certificate_date');
        $date = clean_certificate_date($raw);
        if ('' !== \trim($raw) && '' === $date) {
            return bad_request('donor_invalid_certificate_date', 'certificate_date must be a date as YYYY-MM-DD, or empty.');
        }
    }

    $pangolin = null;
    if ($request->has_param('pangolin')) {
        $pangolin = \rest_sanitize_boolean($request->get_param('pangolin'));
    }

    return [$date, $pangolin];
}

/** The extra fields every API answer about a message carries. */
function pangolin_response_fields(int $post_id): array {
    $date = (string) \get_post_meta($post_id, META_CERTIFICATE_DATE, true);

    return [
        'certificate_date' => '' !== $date ? $date : null,
        'pangolin'         => '1' === (string) \get_post_meta($post_id, META_HAS_PANGOLIN, true),
        'pangolin_serial'  => format_serial(pangolin_serial($post_id)) ?: null,
        'edit_url'         => \admin_url('post.php?post=' . $post_id . '&action=edit'),
    ];
}

/** The three records for the pangolin's NFC tag, in order. */
function nfc_records(int $post_id, string $page_url): array {
    $records = [['type' => 'URL', 'value' => $page_url]];

    $serial = format_serial(pangolin_serial($post_id));
    if ('' !== $serial) {
        $records[] = ['type' => 'Text', 'value' => 'Serial number: ' . $serial];
    }

    $date = (string) \get_post_meta($post_id, META_CERTIFICATE_DATE, true);
    if ('' !== $date) {
        $records[] = ['type' => 'Text', 'value' => 'Certificate date: ' . $date];
    }

    return $records;
}

// ---- editor ------------------------------------------------------------------

\add_action('add_meta_boxes', __NAMESPACE__ . '\\add_pangolin_meta_box');
function add_pangolin_meta_box() {
    \add_meta_box('donor_pangolin_meta', __('Pangolin and NFC tag', 'donor-thank-you'), __NAMESPACE__ . '\\render_pangolin_meta_box', CPT_SLUG, 'side');
}

function render_pangolin_meta_box(\WP_Post $post) {
    $has    = '1' === (string) \get_post_meta($post->ID, META_HAS_PANGOLIN, true);
    $date   = (string) \get_post_meta($post->ID, META_CERTIFICATE_DATE, true);
    $serial = format_serial(pangolin_serial($post->ID));
    $token  = (string) \get_post_meta($post->ID, META_TOKEN, true);

    \wp_nonce_field('donor_pangolin_' . $post->ID, 'donor_pangolin_nonce');
    ?>
    <p>
        <label><input type="checkbox" name="donor_has_pangolin" value="1" <?php \checked($has); ?>>
            <?php \esc_html_e('Has a 3D-printed pangolin', 'donor-thank-you'); ?></label>
    </p>
    <p>
        <label for="donor_certificate_date"><?php \esc_html_e('Certificate date', 'donor-thank-you'); ?></label><br>
        <input type="date" id="donor_certificate_date" name="donor_certificate_date" value="<?php echo \esc_attr($date); ?>">
    </p>
    <p><?php \esc_html_e('Serial number:', 'donor-thank-you'); ?>
        <strong><?php echo '' !== $serial ? \esc_html($serial) : \esc_html__('given when saved with a pangolin', 'donor-thank-you'); ?></strong></p>
    <?php
    if (!$has || '' === $token) {
        return;
    }
    ?>
    <hr>
    <p><strong><?php \esc_html_e('NFC tag records', 'donor-thank-you'); ?></strong><br>
        <span class="description"><?php \esc_html_e('Add these in NFC Tools, in this order, then write the tag.', 'donor-thank-you'); ?></span></p>
    <ol class="donor-nfc-records" style="margin-left:1.2em">
        <?php foreach (nfc_records($post->ID, page_url($token)) as $record) : ?>
            <li style="margin-bottom:.6em">
                <?php echo \esc_html($record['type']); ?><br>
                <input type="text" readonly style="width:100%" value="<?php echo \esc_attr($record['value']); ?>">
                <button type="button" class="button button-small donor-copy"><?php \esc_html_e('Copy', 'donor-thank-you'); ?></button>
            </li>
        <?php endforeach; ?>
    </ol>
    <script>
    document.querySelectorAll('.donor-nfc-records .donor-copy').forEach(function (button) {
        button.addEventListener('click', function () {
            var field = button.parentNode.querySelector('input');
            var done = function () { button.textContent = <?php echo \wp_json_encode(\__('Copied', 'donor-thank-you')); ?>; };
            if (navigator.clipboard) { navigator.clipboard.writeText(field.value).then(done); }
            else { field.select(); document.execCommand('copy'); done(); }
        });
    });
    </script>
    <?php
}

\add_action('save_post_' . CPT_SLUG, __NAMESPACE__ . '\\save_pangolin_meta_box', 20);
function save_pangolin_meta_box($post_id) {
    if (\defined('DOING_AUTOSAVE') && DOING_AUTOSAVE) return;
    if (\wp_is_post_revision($post_id)) return;
    if (!isset($_POST['donor_pangolin_nonce']) || !\wp_verify_nonce(\sanitize_text_field(\wp_unslash($_POST['donor_pangolin_nonce'])), 'donor_pangolin_' . $post_id)) return;
    if (!\current_user_can('edit_post', $post_id)) return;

    $date = clean_certificate_date(\wp_unslash($_POST['donor_certificate_date'] ?? ''));
    apply_pangolin_details((int) $post_id, $date, !empty($_POST['donor_has_pangolin']));
}

// ---- settings ----------------------------------------------------------------

\add_action('admin_init', __NAMESPACE__ . '\\register_serial_setting');
function register_serial_setting() {
    \register_setting('donor_pangolin_settings', OPTION_NEXT_SERIAL, [
        'type'              => 'integer',
        'sanitize_callback' => static fn($v) => \max(1, (int) $v),
        'default'           => DEFAULT_NEXT_SERIAL,
    ]);
}

\add_action('admin_menu', __NAMESPACE__ . '\\add_serial_settings_page');
function add_serial_settings_page() {
    \add_submenu_page('edit.php?post_type=' . CPT_SLUG, 'Pangolin serials', 'Pangolin serials', 'manage_options', 'donor_pangolin_serials', __NAMESPACE__ . '\\render_serial_settings_page');
}

function render_serial_settings_page() {
    ?>
    <div class="wrap">
        <h1><?php \esc_html_e('Pangolin serials', 'donor-thank-you'); ?></h1>
        <form method="post" action="options.php">
            <?php \settings_fields('donor_pangolin_settings'); ?>
            <table class="form-table">
                <tr>
                    <th scope="row"><label for="<?php echo \esc_attr(OPTION_NEXT_SERIAL); ?>"><?php \esc_html_e('Next serial number', 'donor-thank-you'); ?></label></th>
                    <td>
                        <input type="number" min="1" id="<?php echo \esc_attr(OPTION_NEXT_SERIAL); ?>" name="<?php echo \esc_attr(OPTION_NEXT_SERIAL); ?>" value="<?php echo \esc_attr((string) next_serial()); ?>">
                        <p class="description"><?php \esc_html_e('Given to the next donor message saved with a pangolin. Numbers already in use are skipped.', 'donor-thank-you'); ?></p>
                    </td>
                </tr>
            </table>
            <?php \submit_button(); ?>
        </form>
    </div>
    <?php
}
