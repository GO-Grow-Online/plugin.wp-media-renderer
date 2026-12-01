<?php
/**
 * GO - Media Renderer
 * Extended Imagick image editor for optimal WebP compression and metadata stripping.
 */

if (!defined('ABSPATH')) {
    exit;
}

if (class_exists('WP_Image_Editor_Imagick') && !class_exists('GO_WP_Image_Editor_Imagick', false)) {
    class GO_WP_Image_Editor_Imagick extends WP_Image_Editor_Imagick {

        /**
         * Tracks whether an active _save() call is encoding WebP output.
         *
         * @var bool
         */
        private $go_saving_webp = false;

        /**
         * Target quality to enforce for WebP saves (prevents core PNG/lossless override).
         *
         * @var int|null
         */
        private $go_target_webp_quality = null;

        /**
         * Apply high-efficiency lossy WebP encoding options on the Imagick instance.
         *
         * @param Imagick|null $target_image
         * @param int|null     $quality
         */
        protected function go_apply_webp_options($target_image = null, ?int $quality = null): void {
            $img = ($target_image instanceof Imagick) ? $target_image : $this->image;
            if (!($img instanceof Imagick)) {
                return;
            }

            try {
                $img->setOption('webp:method', '6');
                $img->setOption('webp:lossless', 'false');

                $q = $quality !== null ? $quality : (int) $this->get_quality();
                if ($q > 0) {
                    $img->setImageCompressionQuality($q);
                    if (method_exists($img, 'setCompressionQuality')) {
                        $img->setCompressionQuality($q);
                    }
                }
            } catch (\Throwable $e) {
                // Ignore if the server's Imagick build lacks specific WebP delegates/options.
            }
        }

        /**
         * Strip EXIF/XMP/IPTC/comment metadata while preserving the ICC color profile (e.g. sRGB).
         *
         * @param Imagick|null $target_image
         */
        protected function go_strip_metadata_keep_icc($target_image = null): void {
            $img = ($target_image instanceof Imagick) ? $target_image : $this->image;
            if (!($img instanceof Imagick)) {
                return;
            }

            try {
                // Respect EXIF orientation before stripping metadata.
                if (method_exists($img, 'getImageOrientation') && method_exists($img, 'autoOrient')) {
                    if ($img->getImageOrientation() > 1) {
                        $img->autoOrient();
                    }
                }

                $icc_profile = null;
                if (method_exists($img, 'getImageProfiles')) {
                    $profiles = $img->getImageProfiles('icc', true);
                    if (!empty($profiles['icc'])) {
                        $icc_profile = $profiles['icc'];
                    }
                }

                $img->stripImage();

                if ($icc_profile !== null && method_exists($img, 'profileImage')) {
                    $img->profileImage('icc', $icc_profile);
                }
            } catch (\Throwable $e) {
                // Fallback silently if stripping fails on a given Imagick build.
            }
        }

        /**
         * Override set_quality() so WordPress core does not force lossless/100 WebP on PNG sources.
         *
         * @param int|null $quality
         * @param array    $dims
         * @return true|WP_Error
         */
        public function set_quality($quality = null, $dims = array()) {
            $res = parent::set_quality($quality, $dims);

            if (!is_wp_error($res) && $this->go_saving_webp) {
                $this->go_apply_webp_options($this->image, $this->go_target_webp_quality);
            }

            return $res;
        }

        /**
         * Override _save() to strip unnecessary metadata and enforce WebP options when saving WebP.
         *
         * @param Imagick     $image
         * @param string|null $filename
         * @param string|null $mime_type
         * @return array|WP_Error
         */
        protected function _save($image, $filename = null, $mime_type = null) {
            list($resolved_filename, $extension, $resolved_mime) = $this->get_output_format($filename, $mime_type);
            $is_webp = ($resolved_mime === 'image/webp') || (strtolower((string) $extension) === 'webp');

            if (!$is_webp) {
                return parent::_save($image, $filename, $mime_type);
            }

            $this->go_strip_metadata_keep_icc($image);
            $this->go_target_webp_quality = (int) $this->get_quality();
            $this->go_saving_webp         = true;
            $this->go_apply_webp_options($image, $this->go_target_webp_quality);

            try {
                return parent::_save($image, $filename, $mime_type);
            } finally {
                $this->go_saving_webp         = false;
                $this->go_target_webp_quality = null;
            }
        }
    }
}
