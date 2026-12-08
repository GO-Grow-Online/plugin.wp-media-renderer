<?php
/**
 * Plugin Name: GO - Media Renderer
 * Description: Display images & videos with render_image() & render_video(), powerful and light functions that bring performance and accessibility to your theme.
 * Version: 1.3.2
 * Author URI: https://grow-online.be
 * Author: Grow Online
 * Text Domain: go-media-renderer
 */

if (!defined('ABSPATH')) {
    exit; // Exit if accessed directly
}

if (!defined('GO_MEDIA_RENDERER_VERSION')) {
    define('GO_MEDIA_RENDERER_VERSION', '1.3.2');
}

if (!defined('GO_MEDIA_RENDERER_FILE')) {
    define('GO_MEDIA_RENDERER_FILE', __FILE__);
}

// Load update checker
require 'plugin-update-checker/plugin-update-checker.php';
use YahnisElsts\PluginUpdateChecker\v5\PucFactory;

$myUpdateChecker = PucFactory::buildUpdateChecker(
    'https://raw.githubusercontent.com/GO-Grow-Online/plugin.wp-media-renderer/refs/heads/main/wp-media-renderer-version.json',
    __FILE__,
    'wordpress-media-renderer'
);

// Check if ACF is available, otherwise plugin won't work
if (!function_exists('acf_add_local_field_group')) {
    add_action('admin_notices', function () {
        echo '<div class="notice notice-error"><p><strong>'
            . esc_html__('Plugins manquants', 'go-media-renderer')
            . '</strong> : '
            . esc_html__('Rendez-vous dans "thème", "Install Plugins". Installez et/ou activez ensuite les plugins affichés.', 'go-media-renderer')
            . '</p></div>';
    });
    return;
}

// Plugin deactivation handler - mandatory to have it in main file with the use of __FILE__
register_deactivation_hook(__FILE__, function () {
    wp_clear_scheduled_hook('wp_media_renderer_auto_license_check');

    // Update WP database
    update_option('wp_media_renderer_license_status', 'inactive');
    update_option('wp_media_renderer_license_message', __('Le plugin a été désactivé. La licence est mise en pause.', 'go-media-renderer'));

    // Update remote license database
    $license_key = get_option('wp_media_renderer_license_key', '');
    $domain      = home_url();

    if (!empty($license_key)) {
        wp_remote_post('https://grow-online.be/licences/go-image-renderer-licence-deactivate.php', [
            'timeout' => 15,
            'body'    => [
                'license_key' => $license_key,
                'domain'      => $domain,
            ],
        ]);
    }
});

// Required modules
require_once __DIR__ . '/admin/wp_medias_settings.php';
require_once __DIR__ . '/admin/acf_fields_settings.php';
require_once __DIR__ . '/admin/licence.php';

$license_status = get_option('wp_media_renderer_license_status', 'inactive');

// If license is active, load full render functions; otherwise load lightweight fallbacks
if ($license_status === 'active') {
    require_once __DIR__ . '/admin/render_functions.php';
} else {
    function render_image($args = []) {
        $norm      = function_exists('go_normalize_attachment_data') ? go_normalize_attachment_data($args['img'] ?? null) : [];
        $image_id  = $norm['id'] ?? 0;
        $image_url = $norm['url'] ?? '';

        if (!$image_url && $image_id) {
            $image_url = wp_get_attachment_image_url($image_id, 'full');
        }

        if ($image_url) {
            $alt_text = (isset($args['alt']) && $args['alt'] !== '')
                ? $args['alt']
                : (!empty($norm['alt']) ? $norm['alt'] : ($image_id ? get_post_meta($image_id, '_wp_attachment_image_alt', true) : ''));
            $dim_attr = (!empty($norm['width']) && !empty($norm['height']))
                ? sprintf(' width="%d" height="%d"', (int) $norm['width'], (int) $norm['height'])
                : '';

            printf(
                '<div class="img-wrap"><img src="%s" alt="%s" loading="lazy" decoding="async"%s></div>',
                esc_url($image_url),
                esc_attr($alt_text),
                $dim_attr
            );

            if (is_user_logged_in()) {
                echo '<span class="admin-msg">' . esc_html__("Image renderer's licence is not active. The performances of your website are impacted.", 'go-media-renderer') . '</span>';
            }
        }
    }

    function render_video($args = []) {
        $norm      = function_exists('go_normalize_attachment_data') ? go_normalize_attachment_data($args['video'] ?? null) : [];
        $video_id  = (int) ($norm['id'] ?? 0);
        $video_url = !empty($norm['url']) ? $norm['url'] : ($video_id ? wp_get_attachment_url($video_id) : '');

        if (empty($video_url)) {
            if (is_user_logged_in()) {
                echo '<span class="admin-msg">' . esc_html__('Media renderer is not active, and the video data is invalid.', 'go-media-renderer') . '</span>';
            }
            return;
        }

        $poster_url = '';
        if ($video_id && function_exists('get_field')) {
            $thumbnail = get_field('thumbnail', $video_id);
            if (!empty($thumbnail) && function_exists('go_normalize_attachment_data')) {
                $thumb_norm = go_normalize_attachment_data($thumbnail);
                $poster_url = !empty($thumb_norm['url'])
                    ? $thumb_norm['url']
                    : (!empty($thumb_norm['id']) ? (wp_get_attachment_image_url($thumb_norm['id'], 'full') ?: '') : '');
            }
        }

        $video_meta = ($video_id && function_exists('go_get_attachment_metadata_cached'))
            ? go_get_attachment_metadata_cached($video_id)
            : ($video_id ? wp_get_attachment_metadata($video_id) : []);
        $vid_w      = !empty($video_meta['width']) ? (int) $video_meta['width'] : (int) ($norm['width'] ?? 0);
        $vid_h      = !empty($video_meta['height']) ? (int) $video_meta['height'] : (int) ($norm['height'] ?? 0);
        $dim_attr   = ($vid_w > 0 && $vid_h > 0) ? sprintf(' width="%d" height="%d"', $vid_w, $vid_h) : '';
        $poster_att = !empty($poster_url) ? sprintf(' poster="%s"', esc_url($poster_url)) : '';
        $mime_type  = !empty($norm['mime_type']) ? $norm['mime_type'] : ($video_id ? (get_post_mime_type($video_id) ?: 'video/mp4') : 'video/mp4');

        if (is_user_logged_in()) {
            echo '<span class="admin-msg">' . esc_html__("Video renderer's licence is not active. The performances of your website are impacted.", 'go-media-renderer') . '</span>';
        }

        printf(
            '<div class="vid-wrap"><video controls preload="none" playsinline%s%s><source src="%s" type="%s"></video></div>',
            $poster_att,
            $dim_attr,
            esc_url($video_url),
            esc_attr($mime_type)
        );
    }

    function get_svg($svg, $is_path = false) {
        if ($is_path && is_string($svg) && file_exists($svg)) {
            $html = file_get_contents($svg);
            return $html !== false ? $html : '';
        }

        if (is_array($svg) && !empty($svg['url'])) {
            return '<img src="' . esc_url($svg['url']) . '" alt="">';
        }

        if (is_user_logged_in()) {
            return '<span class="admin-msg">' . esc_html__('Media renderer is not active. Icons cannot be rendered.', 'go-media-renderer') . '</span>';
        }

        return '';
    }
}

add_action('wp_enqueue_scripts', 'go_media_renderer_code');
add_action('enqueue_block_assets', 'go_media_renderer_editor_code');

function go_media_renderer_code() {
    // 1. Register video JS & CSS (enqueued on-demand inside render_video() only)
    wp_register_script(
        'go-media-renderer-js',
        plugins_url('assets/js/wp_media_renderer.js', __FILE__),
        [],
        GO_MEDIA_RENDERER_VERSION,
        [
            'in_footer' => true,
            'strategy'  => 'defer',
        ]
    );

    wp_register_style(
        'go-media-renderer-video',
        plugins_url('assets/css/wp_media_renderer_video.css', __FILE__),
        [],
        GO_MEDIA_RENDERER_VERSION,
        'all'
    );

    // 2. Image styles: inlined in <head> by default (0 HTTP requests, 0 render-blocking, 0 CLS)
    $inline_image_css = apply_filters('go_media_renderer_inline_image_css', true);
    if ($inline_image_css) {
        $images_css_path = __DIR__ . '/assets/css/wp_media_renderer_images.css';
        if (file_exists($images_css_path)) {
            $images_css = file_get_contents($images_css_path);
            if ($images_css !== false && $images_css !== '') {
                wp_register_style('go-media-renderer-images', false, [], GO_MEDIA_RENDERER_VERSION);
                wp_enqueue_style('go-media-renderer-images');
                wp_add_inline_style('go-media-renderer-images', $images_css);
            }
        }
    } else {
        wp_enqueue_style(
            'go-media-renderer-images',
            plugins_url('assets/css/wp_media_renderer_images.css', __FILE__),
            [],
            GO_MEDIA_RENDERER_VERSION,
            'all'
        );
    }
}

function go_media_renderer_editor_code() {
    // Guard against front-end execution (enqueue_block_assets fires on both front-end and editor)
    if (!is_admin()) {
        return;
    }

    wp_enqueue_style(
        'go-media-renderer-images-editor',
        plugins_url('assets/css/wp_media_renderer_images.css', __FILE__),
        [],
        GO_MEDIA_RENDERER_VERSION,
        'all'
    );

    wp_enqueue_style(
        'go-media-renderer-video-editor',
        plugins_url('assets/css/wp_media_renderer_video.css', __FILE__),
        [],
        GO_MEDIA_RENDERER_VERSION,
        'all'
    );
}
