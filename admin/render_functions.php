<?php

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Helper to generate 1x (and optional opt-in DPR variants like [1, 2]) capped at source width.
 *
 * @param mixed      $target_img
 * @param mixed      $size_spec
 * @param bool|array $crop
 * @param mixed      $dpr_arg    null/false for standard 1x, or array e.g. [1, 2]
 * @return array|null ['url', 'srcset', 'width', 'height', 'mime_type', 'is_svg']
 */
function go_build_dpr_source($target_img, $size_spec, $crop = true, $dpr_arg = null): ?array {
    $base = go_resize_image_on_the_fly($target_img, $size_spec, null, $crop);
    if (!$base || empty($base['url'])) {
        return null;
    }

    $base_url = $base['url'];
    $base_w   = (int) ($base['width'] ?? 0);
    $base_h   = (int) ($base['height'] ?? 0);
    $mime     = $base['mime_type'] ?? 'image/webp';
    $is_svg   = !empty($base['is_svg']);

    $result = [
        'url'       => $base_url,
        'srcset'    => '',
        'width'     => $base_w,
        'height'    => $base_h,
        'mime_type' => $mime,
        'is_svg'    => $is_svg,
    ];

    if ($is_svg || $base_w <= 0 || empty($dpr_arg)) {
        return $result;
    }

    // Normalize DPR list (accept [1, 2] or true -> [1, 2])
    $raw_factors = ($dpr_arg === true) ? [1, 2] : (is_array($dpr_arg) ? $dpr_arg : []);
    $factors     = [];
    foreach ($raw_factors as $f) {
        if (is_numeric($f) && (float) $f > 1.0) {
            $factors[] = (float) $f;
        }
    }
    if (empty($factors)) {
        return $result;
    }

    $factors = array_values(array_unique($factors));
    sort($factors, SORT_NUMERIC);

    $target_norm = go_normalize_attachment_data($target_img);
    $orig_w      = (int) ($target_norm['width'] ?? 0);
    $orig_h      = (int) ($target_norm['height'] ?? 0);

    // Do not upscale if source width is already <= 1x rendered width
    if ($orig_w <= $base_w) {
        return $result;
    }

    $target_specs = go_resolve_target_dimensions($size_spec, null, $crop);
    $effective_c  = $target_specs['crop'];

    $entries = [esc_url_raw($base_url) . ' 1x'];
    $seen    = [$base_url => true];

    foreach ($factors as $factor) {
        $req_w = (int) round($base_w * $factor);
        $req_h = ($base_h > 0) ? (int) round($base_h * $factor) : 0;

        // Cap at source dimensions while keeping aspect ratio
        if ($req_w > $orig_w) {
            $scale = $orig_w / $base_w;
            $req_w = $orig_w;
            $req_h = ($base_h > 0) ? (int) round($base_h * $scale) : 0;
        }
        if ($orig_h > 0 && $req_h > $orig_h && $base_h > 0) {
            $scale = $orig_h / $base_h;
            $req_h = $orig_h;
            $req_w = (int) round($base_w * $scale);
        }

        if ($req_w <= $base_w) {
            continue;
        }

        $hi = go_resize_image_on_the_fly($target_img, [$req_w, $req_h], null, $effective_c);
        if ($hi && !empty($hi['url']) && empty($seen[$hi['url']]) && (int) ($hi['width'] ?? 0) > $base_w) {
            $seen[$hi['url']] = true;
            $desc             = (fmod($factor, 1.0) === 0.0)
                ? ((int) $factor . 'x')
                : (rtrim(rtrim(number_format($factor, 2, '.', ''), '0'), '.') . 'x');
            $entries[]        = esc_url_raw($hi['url']) . ' ' . $desc;
        }
    }

    if (count($entries) > 1) {
        $result['srcset'] = implode(', ', $entries);
    }

    return $result;
}

/**
 * Formats optional width/height HTML attributes when both dimensions are positive.
 */
function go_format_dimension_attrs(int $w, int $h): string {
    if ($w > 0 && $h > 0) {
        return sprintf(' width="%d" height="%d"', $w, $h);
    }
    return '';
}

function render_image($args = []) {

    // If image is empty, look for placeholder in ACF options
    $raw_img = !empty($args['img']) ? $args['img'] : (function_exists('get_field') ? get_field('img_placeholder', 'options') : null);

    // Normalize image data (support int ID, ACF array, URL)
    $norm   = go_normalize_attachment_data($raw_img);
    $img_id = $norm['id'];

    // Only read ACF fields when not already explicitly passed in $args (memoized per request)
    $default_force_portrait = array_key_exists('force_portrait', $args)
        ? (bool) $args['force_portrait']
        : (bool) go_get_attachment_acf_field($img_id, 'force_portrait');

    $default_display_legend = array_key_exists('display_legend', $args)
        ? (bool) $args['display_legend']
        : (bool) go_get_attachment_acf_field($img_id, 'display_legend');

    $default_seamless = array_key_exists('seamless', $args)
        ? (bool) $args['seamless']
        : (bool) go_get_attachment_acf_field($img_id, 'seamless');

    $defaults = [
        'img'            => null,
        'format'         => null,
        'sizes'          => null,
        'crop'           => true,
        'fs'             => false,
        'defer'          => true,
        'fetchpriority'  => null,
        'dpr'            => null,
        'seamless'       => $default_seamless,
        'force_portrait' => $default_force_portrait,
        'display_legend' => $default_display_legend,
        'figcaption'     => $default_display_legend,
        'alt'            => null,
        'class'          => '',
        'img_class'      => '',
    ];

    $args = wp_parse_args($args, $defaults);

    // Auto-detect if 'sizes' was passed as a single dimension array (e.g. [250, 250])
    // rather than a media queries map (e.g. ['(max-width: 500px)' => [420, 220]])
    if (empty($args['format']) && !empty($args['sizes']) && is_array($args['sizes'])) {
        if (isset($args['sizes'][0]) && is_numeric($args['sizes'][0])) {
            $args['format'] = $args['sizes'];
            $args['sizes']  = null;
        }
    }

    $has_image     = !empty($norm['url']) || !empty($img_id);
    $is_svg        = ($norm['mime_type'] === 'image/svg+xml') || preg_match('/\.svg$/i', $norm['url']);
    $loading       = $args['defer'] ? 'lazy' : 'eager';
    $decoding_attr = $args['defer'] ? ' decoding="async"' : '';

    // Decoupled fetchpriority resolution (backwards compatible when null)
    $fetchpriority_attr = '';
    if ($args['fetchpriority'] === null) {
        if (!$args['defer']) {
            $fetchpriority_attr = ' fetchpriority="high"';
        }
    } elseif (is_string($args['fetchpriority'])) {
        $fp_val = strtolower(trim($args['fetchpriority']));
        if (in_array($fp_val, ['high', 'low', 'auto'], true)) {
            $fetchpriority_attr = ' fetchpriority="' . esc_attr($fp_val) . '"';
        }
    }

    // Alt text
    $alt = ($args['alt'] !== null && $args['alt'] !== '') ? $args['alt'] : (!empty($norm['alt']) ? $norm['alt'] : '');

    // Caption and Schema.org metadata (only needed when figcaption is enabled)
    $caption     = '';
    $description = '';
    $title       = '';
    if ($args['figcaption']) {
        $localized_id = ($img_id && function_exists('go_get_localized_attachment_id'))
            ? go_get_localized_attachment_id($img_id)
            : $img_id;

        if ($localized_id && $localized_id !== $img_id) {
            $caption     = wp_get_attachment_caption($localized_id) ?: '';
            $description = get_post_field('post_content', $localized_id) ?: '';
            $title       = get_the_title($localized_id) ?: '';
        }

        if ($caption === '') {
            $caption = is_array($raw_img) && !empty($raw_img['caption'])
                ? $raw_img['caption']
                : ($img_id ? (wp_get_attachment_caption($img_id) ?: '') : '');
        }
        if ($description === '') {
            $description = is_array($raw_img) && !empty($raw_img['description']) ? $raw_img['description'] : '';
        }
        if ($title === '') {
            $title = is_array($raw_img) && !empty($raw_img['name'])
                ? $raw_img['name']
                : ($img_id ? (get_the_title($img_id) ?: '') : '');
        }
    }

    // Container CSS classes
    $wrap_classes = ['img-wrap'];
    if (!empty($args['force_portrait'])) $wrap_classes[] = 'img-wrap--portrait';
    if (!empty($args['seamless']))       $wrap_classes[] = 'img-wrap--seamless';
    if (!empty($args['display_legend'])) $wrap_classes[] = 'img-wrap--displayLegend';
    if (!empty($args['class']))          $wrap_classes[] = trim((string) $args['class']);

    $img_class = 'img-wrap__img' . (!empty($args['img_class']) ? ' ' . trim((string) $args['img_class']) : '');
    ?>

    <div class="<?php echo esc_attr(implode(' ', $wrap_classes)); ?>">

        <?php if ($has_image) : ?>
            <?php
            // 1. Blurred decorative background image for "force_portrait" mode (never fetchpriority="high")
            if ($args['force_portrait'] && !$is_svg) {
                $bg_thumb = go_resize_image_on_the_fly($raw_img, 'thumbnail', null, true);
                $bg_url   = $bg_thumb['url'] ?? $norm['url'];
                $bg_w     = (int) ($bg_thumb['width'] ?? 0);
                $bg_h     = (int) ($bg_thumb['height'] ?? 0);
                printf(
                    '<img class="img-wrap__bg" loading="lazy" decoding="async" src="%s" alt="" aria-hidden="true"%s>',
                    esc_url($bg_url),
                    go_format_dimension_attrs($bg_w, $bg_h)
                );
            }
            ?>

            <?php if ($args['figcaption']) : ?>
                <figure class="img-wrap__figure" itemscope itemtype="http://schema.org/ImageObject">
            <?php endif; ?>

            <?php
            // CASE 2: Named format or single dimension array -> render simple <img>
            if (!empty($args['format'])) {
                if ($is_svg) {
                    $img_src     = $norm['url'];
                    $srcset_attr = '';
                    $w           = $norm['width'] ?: 650;
                    $h           = $norm['height'] ?: 650;
                } else {
                    $resized     = go_build_dpr_source($raw_img, $args['format'], $args['crop'], $args['dpr']);
                    $img_src     = $resized['url'] ?? $norm['url'];
                    $srcset_attr = !empty($resized['srcset']) ? ' srcset="' . esc_attr($resized['srcset']) . '"' : '';
                    $w           = $resized['width'] ?? ($norm['width'] ?: 650);
                    $h           = $resized['height'] ?? ($norm['height'] ?: 650);
                }

                printf(
                    '<img class="%s" loading="%s"%s%s src="%s"%s alt="%s" width="%d" height="%d">',
                    esc_attr($img_class),
                    esc_attr($loading),
                    $decoding_attr,
                    $fetchpriority_attr,
                    esc_url($img_src),
                    $srcset_attr,
                    esc_attr($alt),
                    (int) $w,
                    (int) $h
                );

            // CASE 3: Custom size parameters defined per screen / media query
            } elseif (!empty($args['sizes']) && is_array($args['sizes'])) {
                if ($is_svg) {
                    printf(
                        '<img class="%s" loading="%s"%s%s src="%s" alt="%s" width="%d" height="%d">',
                        esc_attr($img_class),
                        esc_attr($loading),
                        $decoding_attr,
                        $fetchpriority_attr,
                        esc_url($norm['url']),
                        esc_attr($alt),
                        (int) ($norm['width'] ?: 650),
                        (int) ($norm['height'] ?: 650)
                    );
                } else {
                    $mob_img = go_get_attachment_acf_field($img_id, 'mob_img');
                    $tab_img = go_get_attachment_acf_field($img_id, 'tab_img');

                    $sources_html  = [];
                    $fallback_data = null;

                    // Accepts ['(max-width: 500px)' => [440, 500]] OR [['media' => '...', 'size' => [440, 500], 'crop' => true]]
                    foreach ($args['sizes'] as $key => $rule) {
                        if (is_array($rule) && isset($rule['media'])) {
                            $media     = $rule['media'];
                            $size_spec = $rule['size'] ?? $rule['sizes'] ?? null;
                            $rule_crop = $rule['crop'] ?? $args['crop'];
                        } else {
                            $media     = $key;
                            $size_spec = $rule;
                            $rule_crop = $args['crop'];
                        }

                        // Art direction ACF mob_img / tab_img
                        $target_img = $raw_img;
                        if ($mob_img && preg_match('/max-width:\s*(?:[1-6]\d{2}|7[0-6]\d|500)px/i', $media)) {
                            $target_img = $mob_img;
                        } elseif ($tab_img && preg_match('/(?:max-width:\s*(?:102[0-4]|9\d{2})px|min-width:\s*7\d{2}px)/i', $media)) {
                            $target_img = $tab_img;
                        }

                        $resized = go_build_dpr_source($target_img, $size_spec, $rule_crop, $args['dpr']);
                        if ($resized && !empty($resized['url'])) {
                            $srcset_val     = !empty($resized['srcset']) ? $resized['srcset'] : esc_url_raw($resized['url']);
                            $dim_attrs      = go_format_dimension_attrs((int) ($resized['width'] ?? 0), (int) ($resized['height'] ?? 0));
                            $sources_html[] = sprintf(
                                '<source media="%s" type="%s" srcset="%s"%s>',
                                esc_attr($media),
                                esc_attr($resized['mime_type'] ?? 'image/webp'),
                                esc_attr($srcset_val),
                                $dim_attrs
                            );
                            $fallback_data = $resized;
                        }
                    }

                    if (!$fallback_data) {
                        $fallback_data = go_build_dpr_source($raw_img, 'medium', $args['crop'], $args['dpr']);
                    }
                    $fb_url         = $fallback_data['url'] ?? $norm['url'];
                    $fb_srcset_attr = !empty($fallback_data['srcset']) ? ' srcset="' . esc_attr($fallback_data['srcset']) . '"' : '';
                    $fb_w           = $fallback_data['width'] ?? ($norm['width'] ?: 650);
                    $fb_h           = $fallback_data['height'] ?? ($norm['height'] ?: 650);
                    ?>
                    <picture>
                        <?php echo implode("\n                        ", $sources_html); ?>
                        <img class="<?php echo esc_attr($img_class); ?>" width="<?php echo (int) $fb_w; ?>" height="<?php echo (int) $fb_h; ?>" loading="<?php echo esc_attr($loading); ?>"<?php echo $decoding_attr; ?><?php echo $fetchpriority_attr; ?> alt="<?php echo esc_attr($alt); ?>" src="<?php echo esc_url($fb_url); ?>"<?php echo $fb_srcset_attr; ?>>
                    </picture>
                    <?php
                }

            // CASE 1: Empty sizes -> standard default responsive logic
            } else {
                if ($is_svg) {
                    printf(
                        '<img class="%s" loading="%s"%s%s src="%s" alt="%s" width="%d" height="%d">',
                        esc_attr($img_class),
                        esc_attr($loading),
                        $decoding_attr,
                        $fetchpriority_attr,
                        esc_url($norm['url']),
                        esc_attr($alt),
                        (int) ($norm['width'] ?: 650),
                        (int) ($norm['height'] ?: 650)
                    );
                } else {
                    $mob_img = go_get_attachment_acf_field($img_id, 'mob_img');
                    $tab_img = go_get_attachment_acf_field($img_id, 'tab_img');

                    // Mobile (< 500px): mob_img if present, otherwise thumbnail
                    $mob_src    = $mob_img ?: $raw_img;
                    $mob_data   = go_build_dpr_source($mob_src, 'thumbnail', true, $args['dpr']);
                    $mob_url    = $mob_data['url'] ?? $norm['url'];
                    $mob_srcset = !empty($mob_data['srcset']) ? $mob_data['srcset'] : esc_url_raw($mob_url);
                    $mob_mime   = $mob_data['mime_type'] ?? ($norm['mime_type'] ?: 'image/webp');
                    $mob_dims   = go_format_dimension_attrs((int) ($mob_data['width'] ?? 0), (int) ($mob_data['height'] ?? 0));

                    // Tablet (< 1023px): tab_img if present, otherwise medium
                    $tab_src    = $tab_img ?: $raw_img;
                    $tab_data   = go_build_dpr_source($tab_src, 'medium', false, $args['dpr']);
                    $tab_url    = $tab_data['url'] ?? $norm['url'];
                    $tab_srcset = !empty($tab_data['srcset']) ? $tab_data['srcset'] : esc_url_raw($tab_url);
                    $tab_mime   = $tab_data['mime_type'] ?? ($norm['mime_type'] ?: 'image/webp');
                    $tab_dims   = go_format_dimension_attrs((int) ($tab_data['width'] ?? 0), (int) ($tab_data['height'] ?? 0));

                    // Desktop (>= 1024px): large if fullscreen, otherwise medium (rendered on <img> directly)
                    $desk_format      = $args['fs'] ? 'large' : 'medium';
                    $desk_data        = go_build_dpr_source($raw_img, $desk_format, false, $args['dpr']);
                    $desk_url         = $desk_data['url'] ?? $norm['url'];
                    $desk_srcset_attr = !empty($desk_data['srcset']) ? ' srcset="' . esc_attr($desk_data['srcset']) . '"' : '';

                    $w = $desk_data['width'] ?? ($norm['width'] ?: 650);
                    $h = $desk_data['height'] ?? ($norm['height'] ?: 650);
                    ?>
                    <picture>
                        <source media="(max-width: 500px)" type="<?php echo esc_attr($mob_mime); ?>" srcset="<?php echo esc_attr($mob_srcset); ?>"<?php echo $mob_dims; ?>>
                        <source media="(max-width: 1023px)" type="<?php echo esc_attr($tab_mime); ?>" srcset="<?php echo esc_attr($tab_srcset); ?>"<?php echo $tab_dims; ?>>
                        <img class="<?php echo esc_attr($img_class); ?>" width="<?php echo (int) $w; ?>" height="<?php echo (int) $h; ?>" loading="<?php echo esc_attr($loading); ?>"<?php echo $decoding_attr; ?><?php echo $fetchpriority_attr; ?> alt="<?php echo esc_attr($alt); ?>" src="<?php echo esc_url($desk_url); ?>"<?php echo $desk_srcset_attr; ?>>
                    </picture>
                    <?php
                }
            }
            ?>

            <?php if ($args['figcaption']) : ?>
                <?php if (!empty($caption)) : ?>
                    <figcaption class="img-wrap__figcaption"><?php echo esc_html($caption); ?></figcaption>
                <?php endif; ?>
                <?php if (!empty($norm['url'])) : ?>
                    <meta itemprop="url" content="<?php echo esc_url($norm['url']); ?>" />
                <?php endif; ?>
                <?php if (!empty($description)) : ?>
                    <meta itemprop="description" content="<?php echo esc_attr($description); ?>" />
                <?php endif; ?>
                <?php if (!empty($title)) : ?>
                    <meta itemprop="name" content="<?php echo esc_attr($title); ?>" />
                <?php endif; ?>
                </figure>
            <?php endif; ?>

        <?php else : ?>
            <img class="img-wrap__img" width="650" height="650" loading="<?php echo esc_attr($loading); ?>"<?php echo $decoding_attr; ?><?php echo $fetchpriority_attr; ?> src="<?php echo esc_url(plugins_url('assets/image_placeholder.svg', defined('GO_MEDIA_RENDERER_FILE') ? GO_MEDIA_RENDERER_FILE : dirname(__DIR__) . '/wp_media_renderer.php')); ?>" alt="<?php echo esc_attr(sprintf(__('Logo de %s - Aucune image trouvée', 'go-media-renderer'), get_bloginfo('name'))); ?>">
        <?php endif; ?>
    </div>

    <?php
}

function render_video($args = []) {

    $video = $args['video'] ?? null;

    if (empty($video)) {
        return;
    }

    $video_norm = go_normalize_attachment_data($video);
    $video_id   = (int) ($video_norm['id'] ?? 0);
    $video_url  = $video_norm['url'] ?? '';

    if (empty($video_url)) {
        return;
    }

    // Enqueue video CSS & JS on-demand only when render_video() actually executes
    if (function_exists('wp_enqueue_style')) {
        wp_enqueue_style('go-media-renderer-video');
    }
    if (function_exists('wp_enqueue_script')) {
        wp_enqueue_script('go-media-renderer-js');
    }

    // Resolve boolean options with proper precedence: explicit $args > ACF attachment field > default
    $resolve_bool = function (string $key, bool $default) use ($args, $video_id): bool {
        if (array_key_exists($key, $args) && $args[$key] !== null) {
            return (bool) $args[$key];
        }
        $acf_val = go_get_attachment_acf_field($video_id, $key);
        if ($acf_val !== null && $acf_val !== '') {
            return (bool) $acf_val;
        }
        return $default;
    };

    $autoplay       = $resolve_bool('autoplay', false);
    $loop           = $resolve_bool('loop', false);
    $muted          = $resolve_bool('muted', false);
    $controls       = $resolve_bool('controls', true);
    $controls_muted = $resolve_bool('controls_muted', false);
    $controls_fs    = $resolve_bool('controls_fs', false);
    $fs             = $resolve_bool('fs_vid', false);
    $seamless       = $resolve_bool('seamless', false);
    $is_silent      = $resolve_bool('is_silent', false);
    $defer          = array_key_exists('defer', $args) ? (bool) $args['defer'] : true;
    $figcaption     = array_key_exists('figcaption', $args) ? (bool) $args['figcaption'] : false;

    $resp_video = array_key_exists('vid_resp', $args)
        ? $args['vid_resp']
        : go_get_attachment_acf_field($video_id, 'vid_resp');

    $thumbnail = array_key_exists('thumbnail', $args)
        ? $args['thumbnail']
        : go_get_attachment_acf_field($video_id, 'thumbnail');

    $captions = array_key_exists('captions', $args)
        ? $args['captions']
        : go_get_attachment_acf_field($video_id, 'captions');

    // Real video dimensions from WP attachment metadata (omit width/height if unknown or <= 0)
    $video_meta = go_get_attachment_metadata_cached($video_id);
    $vid_w      = (!empty($video_meta['width']) && (int) $video_meta['width'] > 0)
        ? (int) $video_meta['width']
        : ($video_norm['width'] > 0 ? (int) $video_norm['width'] : 0);
    $vid_h      = (!empty($video_meta['height']) && (int) $video_meta['height'] > 0)
        ? (int) $video_meta['height']
        : ($video_norm['height'] > 0 ? (int) $video_norm['height'] : 0);

    // Normalize thumbnail once (handles ACF image array, attachment ID, or URL)
    $thumb_norm = !empty($thumbnail) ? go_normalize_attachment_data($thumbnail) : null;
    $thumb_url  = '';
    if ($thumb_norm) {
        $thumb_url = !empty($thumb_norm['url'])
            ? $thumb_norm['url']
            : (!empty($thumb_norm['id']) ? (wp_get_attachment_image_url($thumb_norm['id'], 'full') ?: '') : '');
    }

    // Reserve aspect-ratio on .vid-wrap to prevent CLS (video dimensions, or fallback to poster dimensions)
    $ratio_w = ($vid_w > 0 && $vid_h > 0)
        ? $vid_w
        : (!empty($thumb_norm['width']) && !empty($thumb_norm['height']) ? (int) $thumb_norm['width'] : 0);
    $ratio_h = ($vid_w > 0 && $vid_h > 0)
        ? $vid_h
        : (!empty($thumb_norm['width']) && !empty($thumb_norm['height']) ? (int) $thumb_norm['height'] : 0);

    // Video MIME types
    $video_mime = !empty($video_norm['mime_type'])
        ? $video_norm['mime_type']
        : (is_array($video) && !empty($video['subtype']) ? 'video/' . $video['subtype'] : 'video/mp4');

    $resp_norm = !empty($resp_video) ? go_normalize_attachment_data($resp_video) : null;
    $resp_url  = $resp_norm['url'] ?? '';
    $resp_mime = !empty($resp_norm['mime_type'])
        ? $resp_norm['mime_type']
        : (is_array($resp_video) && !empty($resp_video['subtype']) ? 'video/' . $resp_video['subtype'] : 'video/mp4');

    // Captions (.vtt) & WCAG 1.2.2 / Lighthouse video-caption compliance
    $captions_url = '';
    if (is_array($captions)) {
        $captions_url = $captions['url'] ?? '';
    } elseif (is_numeric($captions)) {
        $captions_url = wp_get_attachment_url((int) $captions) ?: '';
    } elseif (is_string($captions)) {
        $captions_url = $captions;
    }

    $srclang              = substr(function_exists('get_locale') ? get_locale() : 'fr_FR', 0, 2);
    $is_decorative_silent = empty($captions_url) && ($is_silent || $muted);
    $aria_hidden_attr     = ($is_decorative_silent && !$controls) ? ' aria-hidden="true"' : '';

    // Video boolean HTML attributes
    $video_attrs  = ' preload="none" playsinline';
    $video_attrs .= $loop ? ' loop' : '';
    $video_attrs .= $muted ? ' muted' : '';
    $video_attrs .= $autoplay ? ' autoplay' : '';
    $video_attrs .= go_format_dimension_attrs($vid_w, $vid_h);
    $video_attrs .= $aria_hidden_attr;

    // Container CSS classes
    $wrap_classes = ['vid-wrap', 'vid-wrap--unTouched', 'vid-wrap--loading', 'vid-wrap--progress-loading'];
    if ($autoplay) {
        $wrap_classes[] = 'vid-wrap--playing';
    }
    if ($seamless) {
        $wrap_classes[] = 'vid-wrap--seamless';
    }
    if (!empty($args['class'])) {
        $wrap_classes[] = trim((string) $args['class']);
    }

    // Schema.org fields (only populated when figcaption is enabled)
    $vid_caption     = '';
    $vid_description = '';
    $vid_title       = '';
    $vid_date        = '';
    if ($figcaption) {
        $localized_vid_id = ($video_id && function_exists('go_get_localized_attachment_id'))
            ? go_get_localized_attachment_id($video_id)
            : $video_id;

        if ($localized_vid_id && $localized_vid_id !== $video_id) {
            $vid_caption     = wp_get_attachment_caption($localized_vid_id) ?: '';
            $vid_description = get_post_field('post_content', $localized_vid_id) ?: '';
            $vid_title       = get_the_title($localized_vid_id) ?: '';
        }

        if ($vid_caption === '') {
            $vid_caption = is_array($video) && !empty($video['caption'])
                ? $video['caption']
                : ($video_id ? (wp_get_attachment_caption($video_id) ?: '') : '');
        }
        if ($vid_description === '') {
            $vid_description = is_array($video) && !empty($video['description']) ? $video['description'] : '';
        }
        if ($vid_title === '') {
            $vid_title = is_array($video) && !empty($video['title'])
                ? $video['title']
                : ($video_id ? (get_the_title($video_id) ?: '') : '');
        }
        $vid_date = is_array($video) && !empty($video['date'])
            ? $video['date']
            : ($video_id ? get_post_field('post_date_gmt', $video_id) : '');
    }

    $label_play   = __('Lire la vidéo', 'go-media-renderer');
    $label_pause  = __('Mettre la vidéo en pause', 'go-media-renderer');
    $label_stop   = __('Arrêter la vidéo', 'go-media-renderer');
    $label_mute   = __('Couper le son', 'go-media-renderer');
    $label_unmute = __('Réactiver le son', 'go-media-renderer');
    $label_fs_in  = __('Plein écran', 'go-media-renderer');
    $label_fs_out = __('Quitter le plein écran', 'go-media-renderer');
    ?>
    <div class="<?php echo esc_attr(implode(' ', $wrap_classes)); ?>">

        <?php if ($figcaption) : ?>
            <figure itemscope itemtype="http://schema.org/VideoObject">
        <?php endif; ?>

        <video class="vid-wrap__video"<?php echo $video_attrs; ?>>
            <?php if ($fs && !empty($resp_url)) : ?>
                <source data-src="<?php echo esc_url($video_url); ?>" type="<?php echo esc_attr($video_mime); ?>" media="only screen and (min-width: 720px)">
                <source data-src="<?php echo esc_url($resp_url); ?>" type="<?php echo esc_attr($resp_mime); ?>" media="only screen and (max-width: 719px)">
            <?php else : ?>
                <source data-src="<?php echo esc_url($video_url); ?>" type="<?php echo esc_attr($video_mime); ?>">
            <?php endif; ?>

            <?php if (!empty($captions_url)) : ?>
                <track kind="captions" src="<?php echo esc_url($captions_url); ?>" srclang="<?php echo esc_attr($srclang); ?>" label="<?php echo esc_attr(__('Sous-titres', 'go-media-renderer')); ?>">
            <?php elseif ($is_decorative_silent) : ?>
                <track kind="captions" src="<?php echo esc_url(plugins_url('assets/captions/empty.vtt', defined('GO_MEDIA_RENDERER_FILE') ? GO_MEDIA_RENDERER_FILE : dirname(__DIR__) . '/wp_media_renderer.php')); ?>" srclang="<?php echo esc_attr($srclang); ?>" label="<?php echo esc_attr(__('Vidéo muette sans dialogue', 'go-media-renderer')); ?>">
            <?php endif; ?>
        </video>

        <?php if ($controls) : ?>
            <div class="vid-wrap__controls" data-state="hidden">
                <button
                    class="vid-wrap__controls__playpause"
                    type="button"
                    data-state="<?php echo $autoplay ? 'pause' : 'play'; ?>"
                    data-label-play="<?php echo esc_attr($label_play); ?>"
                    data-label-pause="<?php echo esc_attr($label_pause); ?>"
                    aria-label="<?php echo esc_attr($autoplay ? $label_pause : $label_play); ?>"
                    aria-pressed="<?php echo $autoplay ? 'true' : 'false'; ?>"
                >
                    <?php echo get_svg(dirname(__DIR__) . '/assets/icons/play.svg', true); ?>
                    <?php echo get_svg(dirname(__DIR__) . '/assets/icons/pause.svg', true); ?>
                </button>
                <button
                    class="vid-wrap__controls__stop"
                    type="button"
                    data-state="stop"
                    aria-label="<?php echo esc_attr($label_stop); ?>"
                >
                    <?php echo get_svg(dirname(__DIR__) . '/assets/icons/stop.svg', true); ?>
                </button>
                <div class="vid-wrap__controls__progress">
                    <input
                        class="vid-wrap__controls__progress-input"
                        type="range"
                        min="0"
                        max="100"
                        step="0.1"
                        value="0"
                        aria-label="<?php echo esc_attr(__('Progression de la vidéo', 'go-media-renderer')); ?>"
                    >
                </div>
                <?php if (!$muted && $controls_muted) : ?>
                    <button
                        class="vid-wrap__controls__mute"
                        type="button"
                        data-state="mute"
                        data-label-mute="<?php echo esc_attr($label_mute); ?>"
                        data-label-unmute="<?php echo esc_attr($label_unmute); ?>"
                        aria-label="<?php echo esc_attr($label_mute); ?>"
                        aria-pressed="false"
                    >
                        <?php echo get_svg(dirname(__DIR__) . '/assets/icons/mute.svg', true); ?>
                        <?php echo get_svg(dirname(__DIR__) . '/assets/icons/unmute.svg', true); ?>
                    </button>
                <?php endif; ?>
                <?php if ($controls_fs) : ?>
                    <button
                        class="vid-wrap__controls__fs"
                        type="button"
                        data-state="go-fullscreen"
                        data-label-enter="<?php echo esc_attr($label_fs_in); ?>"
                        data-label-exit="<?php echo esc_attr($label_fs_out); ?>"
                        aria-label="<?php echo esc_attr($label_fs_in); ?>"
                    >
                        <?php echo get_svg(dirname(__DIR__) . '/assets/icons/fullscreen.svg', true); ?>
                    </button>
                <?php endif; ?>
            </div>
        <?php endif; ?>

        <?php if ($figcaption) : ?>
            <?php if (!empty($vid_caption)) : ?>
                <figcaption><?php echo esc_html($vid_caption); ?></figcaption>
            <?php endif; ?>
            <?php if (!empty($video_url)) : ?>
                <meta itemprop="url" content="<?php echo esc_url($video_url); ?>" />
                <meta itemprop="contentUrl" content="<?php echo esc_url($video_url); ?>" />
            <?php endif; ?>
            <?php if (!empty($vid_description)) : ?>
                <meta itemprop="description" content="<?php echo esc_attr($vid_description); ?>" />
            <?php endif; ?>
            <?php if (!empty($vid_title)) : ?>
                <meta itemprop="name" content="<?php echo esc_attr($vid_title); ?>" />
            <?php endif; ?>
            <?php if (!empty($thumb_url)) : ?>
                <meta itemprop="thumbnailUrl" content="<?php echo esc_url($thumb_url); ?>" />
            <?php endif; ?>
            <?php if (!empty($vid_date) && strtotime($vid_date) !== false) : ?>
                <meta itemprop="uploadDate" content="<?php echo esc_attr(gmdate('Y-m-d\TH:i:s\Z', strtotime($vid_date))); ?>" />
            <?php endif; ?>
            </figure>
        <?php endif; ?>

        <?php if (!empty($thumbnail)) : ?>
            <?php
            $thumb_render_args = [
                'img'   => $thumbnail,
                'defer' => $defer,
            ];
            if (array_key_exists('fetchpriority', $args)) {
                $thumb_render_args['fetchpriority'] = $args['fetchpriority'];
            }
            render_image($thumb_render_args);
            ?>
        <?php endif; ?>
    </div>
    <?php
}

// Display SVG code inline instead of an <img> element
function get_svg($media_file, $is_path = false) {
    if ($is_path) {
        if (is_string($media_file) && file_exists($media_file)) {
            $html = file_get_contents($media_file);
            return $html !== false ? $html : '';
        }
        return '';
    }

    if (is_array($media_file) && ($media_file['mime_type'] ?? '') === 'image/svg+xml' && !empty($media_file['ID'])) {
        $file_path = go_get_attached_file_cached((int) $media_file['ID']);
        if ($file_path && file_exists($file_path)) {
            $html = file_get_contents($file_path);
            return $html !== false ? $html : '';
        }
    }

    return is_user_logged_in()
        ? '<p class="admin-msg">' . esc_html__('Invalid file type. Please upload an SVG.', 'go-media-renderer') . '</p>'
        : '';
}
