<?php
/**
 * Plugin Name: Woo Rounded Percent Coupons (per-line) + Settings
 * Description: Coupons % avec prix de ligne <strong>arrondis à l’euro</strong>. Réglages: WooCommerce > Arrondi coupons % (activer pour tous, suffixe, mode d’arrondi, DEBUG).
 * Version: 1.2.2
 * Author: FLegDev + ChatGPT
 * License: GPL-2.0+
 * Requires at least: 5.0
 * Requires PHP: 7.2
 * Text Domain: woo-rounded-percent-coupons
 */
if (!defined('ABSPATH')) { exit; }

if (!function_exists('is_plugin_active')) {
    require_once ABSPATH . 'wp-admin/includes/plugin.php';
}

// Activation: vérifier WooCommerce
register_activation_hook(__FILE__, function(){
    if (!is_plugin_active('woocommerce/woocommerce.php')) {
        deactivate_plugins(plugin_basename(__FILE__));
        wp_die(esc_html__('WooCommerce doit être actif pour utiliser ce plugin. Activez WooCommerce puis réactivez ce plugin.', 'woo-rounded-percent-coupons'));
    }
});

final class WRCP_Rounded_Percent_Coupons_Pro {
    const OPT_KEY = 'wrcp_options';

    private $options = [
        'enable_all_percent' => 0,     // 0|1
        'code_suffix'        => '-R',  // ex: -R
        'rounding_mode'      => 'round',// round|floor|ceil
        'enable_debug'       => 0,     // 0|1
    ];

    public function __construct() {
        // Load options
        $saved = get_option(self::OPT_KEY, []);
        if (is_array($saved)) {
            $this->options = array_merge($this->options, $saved);
        }

        // Main hook (failsafe wrapper)
        add_filter('woocommerce_coupon_get_discount_amount', [$this, 'filter_discount_amount_failsafe'], 10, 5);

        // Admin UI
        if (is_admin()) {
            add_action('admin_menu', [$this, 'register_admin_menu']);
        }
    }

    /**
     * Failsafe wrapper to prevent fatal errors in production.
     */
    public function filter_discount_amount_failsafe( $discount, $discounting_amount, $cart_item, $single, $coupon ) {
        try {
            return $this->filter_discount_amount( $discount, $discounting_amount, $cart_item, $single, $coupon );
        } catch (\Throwable $e) {
            if (defined('WP_DEBUG') && WP_DEBUG) {
                error_log('[WRCP] Fatal during discount calc: '.$e->getMessage().' @ '.$e->getFile().':'.$e->getLine());
            }
            return $discount; // never break checkout
        }
    }

    /**
     * Discount filter: ensure per-line final price is an integer euro.
     */
    public function filter_discount_amount( $discount, $discounting_amount, $cart_item, $single, $coupon ) {
        if (!class_exists('WC_Coupon')) { return $discount; }
        if (! ($coupon instanceof WC_Coupon)) { return $discount; }
        if (method_exists($coupon,'get_discount_type') && $coupon->get_discount_type() !== 'percent') { return $discount; }
        if ($single === true) { return $discount; } // only line-level

        $enable_all = !empty($this->options['enable_all_percent']);
        $suffix     = isset($this->options['code_suffix']) ? strtolower((string)$this->options['code_suffix']) : '';
        $suffix     = preg_replace('/[^a-z0-9_-]/', '', $suffix); // whitelist
        $suffix_len = strlen($suffix);
        $mode_raw   = isset($this->options['rounding_mode']) ? (string)$this->options['rounding_mode'] : 'round';
        $mode       = sanitize_key($mode_raw);
        if (!in_array($mode, ['round','floor','ceil'], true)) { $mode = 'round'; }

        $enabled_by_suffix = false;
        $code = method_exists($coupon,'get_code') ? strtolower($coupon->get_code()) : '';
        if ($suffix_len > 0 && $suffix_len <= strlen($code)) {
            $enabled_by_suffix = (substr($code, -$suffix_len) === $suffix);
        }

        if ($enable_all !== true && $enabled_by_suffix !== true) {
            return $discount;
        }

        $base    = (float) $discounting_amount;
        $percent = (float) (method_exists($coupon,'get_amount') ? $coupon->get_amount() : 0);
        if (!($base > 0.0 && $percent > 0.0)) { return $discount; }

        $final_theoretical = $base * (1 - $percent / 100);
        switch ($mode) {
            case 'floor': $final_rounded = floor($final_theoretical); break;
            case 'ceil':  $final_rounded = ceil($final_theoretical);  break;
            default:      $final_rounded = round($final_theoretical, 0);
        }
        $new_discount = $base - $final_rounded;
        if ($new_discount < 0.0) { $new_discount = 0.0; }
        if ($new_discount > $base) { $new_discount = $base; }

        // DEBUG: Woo logger if available
        if (!empty($this->options['enable_debug']) && function_exists('wc_get_logger')) {
            $logger = wc_get_logger();
            $ctx = ['source' => 'wrcp-rounded-percent'];
            $product_name = '';
            if (is_array($cart_item) && isset($cart_item['data']) && is_object($cart_item['data']) && method_exists($cart_item['data'], 'get_name')) {
                $product_name = (string) $cart_item['data']->get_name();
            }
            $logger->info(
                sprintf(
                    'Coupon=%s | Produit="%s" | base=%.4f | percent=%.2f | mode=%s | final_theoretical=%.4f | final_rounded=%.2f | discount_old=%.4f | discount_new=%.4f',
                    $code,
                    $product_name,
                    $base,
                    $percent,
                    $mode,
                    $final_theoretical,
                    $final_rounded,
                    (float) $discount,
                    $new_discount
                ),
                $ctx
            );
        }

        return wc_format_decimal($new_discount, wc_get_price_decimals());
    }

    public function register_admin_menu() {
        add_submenu_page(
            'woocommerce',
            __('Arrondi coupons %', 'woo-rounded-percent-coupons'),
            __('Arrondi coupons %', 'woo-rounded-percent-coupons'),
            'manage_woocommerce',
            'wrcp-settings',
            [$this, 'render_settings_page']
        );
    }

    public function render_settings_page() {
        if (!current_user_can('manage_woocommerce')) {
            wp_die(esc_html__('Vous n’avez pas les droits suffisants.', 'woo-rounded-percent-coupons'));
        }

        $notice_html = '';

        if ('POST' === $_SERVER['REQUEST_METHOD']) {
            if (!check_admin_referer('wrcp_save_settings', 'wrcp_nonce')) {
                wp_die(esc_html__('Échec de vérification du nonce.', 'woo-rounded-percent-coupons'));
            }
            if (!current_user_can('manage_woocommerce')) {
                wp_die(esc_html__('Permissions insuffisantes.', 'woo-rounded-percent-coupons'));
            }

            $enable_all = isset($_POST['enable_all_percent']) ? 1 : 0;
            $suffix_in  = isset($_POST['code_suffix']) ? (string) wp_unslash($_POST['code_suffix']) : '-R';
            $mode_in    = isset($_POST['rounding_mode']) ? (string) wp_unslash($_POST['rounding_mode']) : 'round';
            $debug_in   = isset($_POST['enable_debug']) ? 1 : 0;

            $suffix = preg_replace('/[^a-zA-Z0-9_-]/', '', $suffix_in);
            $mode   = sanitize_key($mode_in);
            if (!in_array($mode, ['round','floor','ceil'], true)) { $mode = 'round'; }

            $new = [
                'enable_all_percent' => $enable_all ? 1 : 0,
                'code_suffix'        => $suffix,
                'rounding_mode'      => $mode,
                'enable_debug'       => $debug_in ? 1 : 0,
            ];

            update_option(self::OPT_KEY, $new, false);
            $this->options = array_merge($this->options, $new);

            $notice_html = '<div class="updated"><p>'.esc_html__('Réglages sauvegardés.', 'woo-rounded-percent-coupons').'</p></div>';
        }

        $enable_all = !empty($this->options['enable_all_percent']) ? 1 : 0;
        $suffix     = isset($this->options['code_suffix']) ? $this->options['code_suffix'] : '-R';
        $mode       = isset($this->options['rounding_mode']) ? $this->options['rounding_mode'] : 'round';
        $debug      = !empty($this->options['enable_debug']) ? 1 : 0;

        echo '<div class="wrap">';
        echo '<h1>'.esc_html__('Arrondi des coupons en % (par ligne)', 'woo-rounded-percent-coupons').'</h1>';
        echo $notice_html; // already escaped
        echo '<form method="post" action="">';
        wp_nonce_field('wrcp_save_settings', 'wrcp_nonce');

        echo '<table class="form-table" role="presentation">';

        echo '<tr>';
        echo '<th scope="row">'.esc_html__('Activer pour tous les coupons %', 'woo-rounded-percent-coupons').'</th>';
        echo '<td><label><input type="checkbox" name="enable_all_percent" value="1" '.checked(1, $enable_all, false).' /> ';
        echo esc_html__('Oui, activer l’arrondi pour tous les coupons de type "Pourcentage".', 'woo-rounded-percent-coupons').'</label>';
        echo '<p class="description">'.esc_html__('Si décoché, vous pouvez activer l’effet par suffixe de code (ci-dessous).', 'woo-rounded-percent-coupons').'</p>';
        echo '</td>';
        echo '</tr>';

        echo '<tr>';
        echo '<th scope="row">'.esc_html__('Suffixe du code promo', 'woo-rounded-percent-coupons').'</th>';
        echo '<td><input type="text" name="code_suffix" value="'.esc_attr($suffix).'" class="regular-text" maxlength="32" />';
        echo '<p class="description">'.esc_html__('Ex: "-R". Laisser vide pour ne pas utiliser de suffixe.', 'woo-rounded-percent-coupons').'</p>';
        echo '</td>';
        echo '</tr>';

        echo '<tr>';
        echo '<th scope="row">'.esc_html__('Mode d’arrondi', 'woo-rounded-percent-coupons').'</th>';
        echo '<td>';
        echo '<select name="rounding_mode">';
        $modes = [
            'round' => __('Arrondi classique (.5 vers le haut)', 'woo-rounded-percent-coupons'),
            'floor' => __('Toujours à l’inférieur', 'woo-rounded-percent-coupons'),
            'ceil'  => __('Toujours à la hausse', 'woo-rounded-percent-coupons'),
        ];
        foreach ($modes as $val => $label) {
            echo '<option value="'.esc_attr($val).'" '.selected($mode, $val, false).'>'.esc_html($label).'</option>';
        }
        echo '</select>';
        echo '</td>';
        echo '</tr>';

        echo '<tr>';
        echo '<th scope="row">'.esc_html__('Activer les logs DEBUG (WooCommerce)', 'woo-rounded-percent-coupons').'</th>';
        echo '<td><label><input type="checkbox" name="enable_debug" value="1" '.checked(1, $debug, false).' /> ';
        echo esc_html__('Écrit les calculs par ligne dans WooCommerce > Statut > Logs (source: wrcp-rounded-percent).', 'woo-rounded-percent-coupons').'</label>';
        echo '<p class="description">'.esc_html__('Astuce: active WP_DEBUG_LOG pour logger aussi dans wp-content/debug.log.', 'woo-rounded-percent-coupons').'</p>';
        echo '</td>';
        echo '</tr>';

        echo '</table>';
        submit_button(esc_html__('Enregistrer les réglages', 'woo-rounded-percent-coupons'));
        echo '</form>';
        echo '</div>';
    }

    /** Static uninstall callback for register_uninstall_hook (no Closure) */
    public static function uninstall() {
        delete_option(self::OPT_KEY);
    }
}

// Boot
add_action('plugins_loaded', function(){
    if (class_exists('WooCommerce')) {
        new WRCP_Rounded_Percent_Coupons_Pro();
    } else {
        if (is_admin()) {
            add_action('admin_notices', function(){
                echo '<div class="notice notice-error"><p>'.esc_html__('Woo Rounded Percent Coupons nécessite WooCommerce actif.', 'woo-rounded-percent-coupons').'</p></div>';
            });
        }
    }
});

// Uninstall cleanup (NO Closure here)
register_uninstall_hook(__FILE__, array('WRCP_Rounded_Percent_Coupons_Pro', 'uninstall'));
