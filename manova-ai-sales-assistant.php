<?php
/**
 * Plugin Name:       Manova AI Sales Assistant
 * Plugin URI:        https://manova.ir/sales-assistant
 * Description:       Connects your WooCommerce store to the Manova AI sales and support assistant: installs the chat widget, keeps products, prices and stock in sync, lets customers track their orders and pay for products right in the chat.
 * Version:           1.7.0
 * Requires at least: 6.3
 * Requires PHP:      7.4
 * Author:            Manova
 * Author URI:        https://manova.ir
 * License:           GPLv2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       manova-ai-sales-assistant
 * WC requires at least: 6.0
 * WC tested up to:   9.3
 */

defined('ABSPATH') || exit;

define('MANOVA_VERSION', '1.7.0');
define('MANOVA_FILE', __FILE__);
if (!defined('MANOVA_URL')) define('MANOVA_URL', 'https://manova.ir');

/**
 * Everything the plugin does, in one place:
 * - keeps the connection key from the Manova panel and introduces the shop to Manova with it;
 * - prints the chat widget on every page of the site;
 * - sends the products (a full sync in batches through WP-Cron, then every change as it happens);
 * - answers Manova's signed "where is this order?" question, only when the order number and the buyer's mobile match;
 * - (only if the shop owner turns it on) tells Manova who a logged-in customer is, with a short-lived signed token, so the
 *   support team sees their name and the customer can ask for their orders without typing a mobile number;
 * - turns a payment card from the chat into a pending order the customer pays on this shop's own checkout, and tells
 *   Manova when it is paid;
 * - (only if the shop owner turns on "abandoned cart reminders" in the Manova panel) adds a "text me a reminder" box to
 *   checkout; once a visitor types a mobile number there, tells Manova what is in the cart, keeps the cart so a link can
 *   put it back, makes a one-time coupon when Manova asks for one, and tells Manova when that order is paid.
 */
final class Manova_Plugin
{
    const OPTION = 'manova_settings';
    const QUEUE = 'manova_queue';
    const SYNC = 'manova_sync';
    const VERSION = 'manova_version';
    const BATCH = 25;

    public static function init()
    {
        add_action('before_woocommerce_init', array(__CLASS__, 'declare_compatibility'));
        add_action('init', array(__CLASS__, 'maybe_upgrade'));
        add_action('manova_refresh', array(__CLASS__, 'refresh'));
        add_action('admin_menu', array(__CLASS__, 'menu'));
        add_action('admin_enqueue_scripts', array(__CLASS__, 'admin_assets'));
        add_action('wp_enqueue_scripts', array(__CLASS__, 'widget'));
        add_filter('script_loader_tag', array(__CLASS__, 'widget_tag'), 10, 2);
        add_filter('plugin_action_links_' . plugin_basename(MANOVA_FILE), array(__CLASS__, 'action_links'));
        add_action('admin_post_manova_connect', array(__CLASS__, 'handle_connect'));
        add_action('admin_post_manova_resync', array(__CLASS__, 'handle_resync'));
        add_action('admin_post_manova_widget', array(__CLASS__, 'handle_widget'));
        add_action('admin_post_manova_identity', array(__CLASS__, 'handle_identity'));
        add_action('admin_init', array(__CLASS__, 'privacy_policy_text'));
        // The logged-in customer's identity: a no-cache AJAX endpoint (never printed into a page that a cache could share),
        // and a small "someone is logged in" cookie so anonymous visitors never cost the shop a request.
        add_action('wp_ajax_manova_identity', array(__CLASS__, 'identity_token'));
        add_action('wp_ajax_nopriv_manova_identity', array(__CLASS__, 'identity_token'));
        add_action('init', array(__CLASS__, 'login_hint'));
        add_action('clear_auth_cookie', array(__CLASS__, 'clear_login_hint'));
        add_action('admin_post_manova_disconnect', array(__CLASS__, 'handle_disconnect'));
        add_action('rest_api_init', array(__CLASS__, 'routes'));
        add_action('woocommerce_order_status_changed', array(__CLASS__, 'payment_changed'), 10, 3);
        // Abandoned-cart reminders (off unless the owner turns them on in the Manova panel).
        add_filter('woocommerce_checkout_fields', array(__CLASS__, 'checkout_field'));
        add_action('woocommerce_init', array(__CLASS__, 'block_checkout_field'));
        add_action('wp_enqueue_scripts', array(__CLASS__, 'cart_script'));
        add_action('wp_ajax_manova_cart', array(__CLASS__, 'cart_seen'));
        add_action('wp_ajax_nopriv_manova_cart', array(__CLASS__, 'cart_seen'));
        add_action('wp_loaded', array(__CLASS__, 'cart_restore'), 20);
        add_action('woocommerce_checkout_create_order', array(__CLASS__, 'cart_on_order'));
        add_action('woocommerce_store_api_checkout_update_order_meta', array(__CLASS__, 'cart_on_order'));
        add_action('woocommerce_checkout_create_order', array(__CLASS__, 'touch_on_order'));
        add_action('woocommerce_store_api_checkout_update_order_meta', array(__CLASS__, 'touch_on_order'));

        add_action('manova_sync_batch', array(__CLASS__, 'sync_batch'));
        add_action('manova_push_queue', array(__CLASS__, 'push_queue'));
        add_action('manova_daily_sync', array(__CLASS__, 'start_sync'));

        // Every change that can alter what a customer sees: saving, stock, price edits through variations, trash and delete.
        add_action('woocommerce_new_product', array(__CLASS__, 'queue_product'));
        add_action('woocommerce_update_product', array(__CLASS__, 'queue_product'));
        add_action('woocommerce_save_product_variation', array(__CLASS__, 'queue_variation'));
        add_action('woocommerce_product_set_stock', array(__CLASS__, 'queue_object'));
        add_action('woocommerce_variation_set_stock', array(__CLASS__, 'queue_object'));
        add_action('woocommerce_product_set_stock_status', array(__CLASS__, 'queue_product'));
        add_action('woocommerce_variation_set_stock_status', array(__CLASS__, 'queue_variation'));
        add_action('wp_trash_post', array(__CLASS__, 'queue_product'));
        add_action('untrashed_post', array(__CLASS__, 'queue_product'));
        add_action('before_delete_post', array(__CLASS__, 'queue_product'));
    }

    /* ---------- Settings ---------- */

    public static function settings()
    {
        $s = get_option(self::OPTION, array());
        return wp_parse_args(is_array($s) ? $s : array(), array('key' => '', 'public_key' => '', 'bot_name' => '', 'widget' => true, 'identity' => false,
            'connected_at' => 0, 'panel_url' => '', 'widget_url' => '', 'orders' => true, 'products' => 0, 'last_error' => '', 'last_sync' => 0,
            'reported' => '', 'recovery' => false));
    }

    private static function save(array $changes)
    {
        update_option(self::OPTION, array_merge(self::settings(), $changes), false);
    }

    private static function connected()
    {
        $s = self::settings();
        return $s['key'] !== '' && $s['public_key'] !== '';
    }

    /** The part of the key that signs Manova's order questions: "mnv_<store>_<secret>". */
    private static function secret()
    {
        $parts = explode('_', self::settings()['key']);
        return count($parts) === 3 ? $parts[2] : '';
    }

    public static function declare_compatibility()
    {
        if (class_exists('\Automattic\WooCommerce\Utilities\FeaturesUtil'))
            \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility('custom_order_tables', MANOVA_FILE, true);
    }

    /* ---------- Talking to Manova ---------- */

    /** @return array|WP_Error the decoded answer */
    private static function api($method, $path, $body = null, $key = null)
    {
        $key = $key !== null ? $key : self::settings()['key'];
        $args = array('method' => $method, 'timeout' => 25, 'headers' => array('Authorization' => 'Bearer ' . $key,
            'Accept' => 'application/json', 'Content-Type' => 'application/json', 'User-Agent' => 'Manova-WooCommerce/' . MANOVA_VERSION));
        if ($body !== null) $args['body'] = wp_json_encode($body);
        $response = wp_remote_request(rtrim(MANOVA_URL, '/') . '/api/v1/external' . $path, $args);
        if (is_wp_error($response)) return $response;
        $code = (int) wp_remote_retrieve_response_code($response);
        $json = json_decode(wp_remote_retrieve_body($response), true);
        if ($code < 200 || $code >= 300) {
            $message = is_array($json) && !empty($json['message']) ? $json['message'] : 'HTTP ' . $code;
            return new WP_Error('manova_http_' . $code, $message);
        }
        return is_array($json) ? $json : array();
    }

    /** Introduces this shop to Manova with the key; Manova answers with the widget's public key. */
    private static function connect($key)
    {
        $result = self::api('POST', '/store/connect', array('siteUrl' => home_url('/'), 'apiUrl' => rest_url('manova/v1'),
            'currency' => function_exists('get_woocommerce_currency') ? get_woocommerce_currency() : null, 'pluginVersion' => MANOVA_VERSION,
            'wcVersion' => defined('WC_VERSION') ? WC_VERSION : null, 'wpVersion' => get_bloginfo('version')), $key);
        if (is_wp_error($result)) return $result;
        $field = function ($name) use ($result) { return isset($result[$name]) && is_scalar($result[$name]) ? (string) $result[$name] : ''; };
        if (!preg_match('/^pk_[A-Za-z0-9]{32}$/', $field('publicKey'))) return new WP_Error('manova_bad_answer', __('Manova sent an answer this plugin does not understand. Update the plugin and try again.', 'manova-ai-sales-assistant'));
        $s = self::settings();
        self::save(array('key' => $key, 'public_key' => $field('publicKey'), 'bot_name' => $field('botName'),
            'panel_url' => self::https_url($field('panelUrl')), 'widget_url' => self::https_url($field('widgetUrl')), 'orders' => !empty($result['ordersEnabled']),
            'products' => (int) $field('products'), 'connected_at' => $s['key'] === $key && $s['connected_at'] ? $s['connected_at'] : time(), 'last_error' => '',
            'reported' => MANOVA_VERSION, 'recovery' => !empty($result['recoveryEnabled'])));
        if (!wp_next_scheduled('manova_daily_sync')) wp_schedule_event(time() + DAY_IN_SECONDS, 'daily', 'manova_daily_sync');
        return true;
    }

    /** Only https addresses from Manova's answer are kept (the widget script and the panel link); anything else is dropped. */
    private static function https_url($url)
    {
        $url = esc_url_raw((string) $url, array('https'));
        return $url !== '' && wp_parse_url($url, PHP_URL_SCHEME) === 'https' && wp_parse_url($url, PHP_URL_HOST) ? $url : '';
    }

    /**
     * Runs once after every install or update of the plugin, including WordPress's automatic background updates (which do
     * not run activation hooks): re-introduces the shop so Manova knows which plugin version answers it (features such as
     * payments in the chat are turned on by version), and puts back the daily sync if it was lost.
     */
    public static function maybe_upgrade()
    {
        $connected = self::connected();
        if (get_option(self::VERSION) !== MANOVA_VERSION) {
            update_option(self::VERSION, MANOVA_VERSION);
            self::cart_table();
            if ($connected && !wp_next_scheduled('manova_refresh')) wp_schedule_single_event(time(), 'manova_refresh');
        }
        if ($connected && !wp_next_scheduled('manova_daily_sync')) wp_schedule_event(time() + HOUR_IN_SECONDS, 'daily', 'manova_daily_sync');
    }

    /** Tells Manova this site's current versions with the saved key (in the background, after an update). */
    public static function refresh()
    {
        if (!self::connected()) return;
        $result = self::connect(self::settings()['key']);
        if (is_wp_error($result)) self::fail($result);
    }

    private static function fail($error)
    {
        self::save(array('last_error' => is_wp_error($error) ? $error->get_error_message() : (string) $error));
    }

    /* ---------- Products ---------- */

    private static function money($amount)
    {
        if ($amount === '' || $amount === null) return null;
        return trim(html_entity_decode(wp_strip_all_tags(wc_price($amount)), ENT_QUOTES, 'UTF-8'));
    }

    /** Text without tags or shortcodes, one line per paragraph, cut to $max characters. */
    private static function plain($html, $max)
    {
        $html = preg_replace('~</(p|li|div|h[1-6]|tr)>|<br\s*/?>~i', "\n", (string) $html);
        $text = wp_strip_all_tags(strip_shortcodes($html));
        $text = html_entity_decode($text, ENT_QUOTES, 'UTF-8');
        $text = trim(preg_replace("/[ \t\x{00A0}]+/u", ' ', preg_replace("/\s*\n\s*/", "\n", $text)));
        return function_exists('mb_substr') && mb_strlen($text) > $max ? mb_substr($text, 0, $max - 1) . '…' : $text;
    }

    /** A weight or length with its unit, or null. */
    private static function measure($value, $unit = '')
    {
        return $value === '' || $value === null ? null : trim(wc_format_localized_decimal($value) . ' ' . $unit);
    }

    /** The product's attributes (material, colour, size...) as name and value list, as the shop shows them. */
    private static function attributes($product)
    {
        $out = array();
        foreach ($product->get_attributes() as $attribute) {
            if (!is_object($attribute) || !method_exists($attribute, 'get_name')) continue;
            $name = $attribute->get_name();
            if ($attribute->is_taxonomy()) {
                $terms = wc_get_product_terms($product->get_id(), $name, array('fields' => 'names'));
                $values = is_wp_error($terms) ? array() : array_values($terms);
            } else {
                $values = array_map('trim', array_map('strval', $attribute->get_options()));
            }
            $values = array_values(array_filter(array_map('wp_strip_all_tags', $values), 'strlen'));
            if (!$values) continue;
            $out[] = array('name' => wp_strip_all_tags(wc_attribute_label($name, $product)), 'values' => array_slice($values, 0, 40), 'variation' => (bool) $attribute->get_variation());
            if (count($out) >= 40) break;
        }
        return $out;
    }

    /** Every model of a variable product: its options (colour, size...), price and stock. */
    private static function variations($product)
    {
        $out = array();
        foreach (array_slice($product->get_children(), 0, 80) as $child) {
            $v = wc_get_product($child);
            if (!$v || !$v->is_type('variation') || $v->get_status() !== 'publish') continue;
            $options = array();
            foreach ($v->get_attributes() as $slug => $value) {
                $label = wc_attribute_label($slug, $product);
                if ($value !== '' && taxonomy_exists($slug)) {
                    $term = get_term_by('slug', $value, $slug);
                    if ($term && !is_wp_error($term)) $value = $term->name;
                }
                $options[] = array('name' => wp_strip_all_tags($label), 'value' => $value === '' ? null : wp_strip_all_tags((string) $value));
            }
            $price = wc_get_price_to_display($v);
            $regular = wc_get_price_to_display($v, array('price' => $v->get_regular_price()));
            $out[] = array('id' => $v->get_id(), 'sku' => $v->get_sku(), 'options' => $options,
                'price_text' => $v->get_price() === '' ? null : self::money($price),
                'regular_price_text' => $v->is_on_sale() && $regular !== '' && (float) $regular > (float) $price ? self::money($regular) : null,
                'in_stock' => $v->is_in_stock(), 'stock_quantity' => $v->managing_stock() ? $v->get_stock_quantity() : null);
        }
        return $out;
    }

    /** What Manova keeps of a product; hidden, draft and private products are sent as "not visible" so they are removed. */
    public static function payload($product)
    {
        if (is_numeric($product)) $product = wc_get_product($product);
        if (!$product || $product->is_type('variation')) return null;
        $id = $product->get_id();
        if ($product->get_status() !== 'publish' || $product->get_catalog_visibility() === 'hidden' || get_post_field('post_password', $id) !== '')
            return array('id' => $id, 'visible' => false);

        $variable = $product->is_type('variable');
        if ($variable) {
            $min = $product->get_variation_price('min', true);
            $max = $product->get_variation_price('max', true);
            $price = $min;
            /* translators: a price range, e.g. "2,900,000 Toman to 3,100,000 Toman". */
            $text = $min === '' ? null : ($min !== $max ? sprintf(__('%1$s to %2$s', 'manova-ai-sales-assistant'), self::money($min), self::money($max)) : self::money($min));
            $regular = $product->get_variation_regular_price('min', true);
        } else {
            $price = wc_get_price_to_display($product);
            $text = $product->get_price() === '' ? null : self::money($price);
            $regular = wc_get_price_to_display($product, array('price' => $product->get_regular_price()));
        }
        $summary = $product->get_short_description();
        if (trim(wp_strip_all_tags($summary)) === '') $summary = wp_trim_words(wp_strip_all_tags($product->get_description()), 70);
        $image = $product->get_image_id() ? wp_get_attachment_image_url($product->get_image_id(), 'woocommerce_thumbnail') : '';
        $names = function ($taxonomy) use ($id) {
            $terms = wp_get_post_terms($id, $taxonomy, array('fields' => 'names'));
            return is_wp_error($terms) ? array() : array_values($terms);
        };
        $buyable = $product->is_type('simple') && $product->is_purchasable() && $product->is_in_stock();
        return array('id' => $id, 'visible' => true, 'name' => $product->get_name(), 'url' => get_permalink($id), 'image' => $image ?: null,
            'sku' => $product->get_sku(), 'type' => $product->get_type(), 'price' => $price === '' ? null : (float) $price,
            'price_text' => $text, 'regular_price_text' => $product->is_on_sale() && $regular !== '' && (float) $regular > (float) $price ? self::money($regular) : null,
            'in_stock' => $product->is_in_stock(), 'stock_quantity' => $product->managing_stock() ? $product->get_stock_quantity() : null,
            'categories' => $names('product_cat'), 'tags' => $names('product_tag'), 'summary' => $summary,
            'description' => self::plain($product->get_description(), 4000), 'short_description' => self::plain($product->get_short_description(), 800),
            'attributes' => self::attributes($product), 'weight' => self::measure($product->get_weight(), get_option('woocommerce_weight_unit')),
            'dimensions' => self::measure($product->get_length()) && self::measure($product->get_width()) && self::measure($product->get_height())
                ? self::measure($product->get_length()) . ' × ' . self::measure($product->get_width()) . ' × ' . self::measure($product->get_height()) . ' ' . get_option('woocommerce_dimension_unit') : null,
            'variations' => $variable ? self::variations($product) : array(),
            'cart_url' => $buyable ? add_query_arg('add-to-cart', $id, wc_get_cart_url()) : null, 'total_sales' => (int) $product->get_total_sales());
    }

    /** A full sync: Manova removes, at the end, every product this sync did not send. */
    public static function start_sync()
    {
        if (!self::connected() || !function_exists('wc_get_products')) return;
        // An update whose report did not reach Manova is reported again by the daily sync.
        if (self::settings()['reported'] !== MANOVA_VERSION) self::refresh();
        $id = 'wp' . wp_generate_password(20, false, false);
        $result = self::api('POST', '/store/sync', array('syncId' => $id, 'phase' => 'start'));
        if (is_wp_error($result)) return self::fail($result);
        update_option(self::SYNC, array('id' => $id, 'page' => 1, 'sent' => 0, 'started' => time()), false);
        wp_clear_scheduled_hook('manova_sync_batch');
        wp_schedule_single_event(time(), 'manova_sync_batch');
    }

    /** One page of products, then the next page is scheduled (or the sync finished). Returns false when nothing is left. */
    public static function sync_batch()
    {
        $sync = get_option(self::SYNC);
        if (!is_array($sync) || empty($sync['id']) || !self::connected()) return false;
        $products = wc_get_products(array('status' => 'publish', 'limit' => self::BATCH, 'page' => (int) $sync['page'], 'orderby' => 'ID', 'order' => 'ASC',
            'type' => array_keys(wc_get_product_types())));
        $batch = array();
        foreach ($products as $product) {
            $p = self::payload($product);
            if ($p && $p['visible']) $batch[] = $p;
        }
        if ($batch) {
            $result = self::api('POST', '/store/products', array('syncId' => $sync['id'], 'products' => $batch));
            if (is_wp_error($result)) {
                self::fail($result);
                // Try the same page again in a few minutes, unless a newer sync replaced this one.
                if ($result->get_error_code() !== 'manova_http_409') wp_schedule_single_event(time() + 300, 'manova_sync_batch');
                else delete_option(self::SYNC);
                return false;
            }
        }
        $sync['sent'] += count($batch);
        if (count($products) < self::BATCH) {
            $result = self::api('POST', '/store/sync', array('syncId' => $sync['id'], 'phase' => 'finish'));
            delete_option(self::SYNC);
            if (is_wp_error($result)) { self::fail($result); return false; }
            self::save(array('products' => (int) $result['products'], 'last_sync' => time(), 'last_error' => ''));
            return false;
        }
        $sync['page']++;
        update_option(self::SYNC, $sync, false);
        wp_schedule_single_event(time(), 'manova_sync_batch');
        return true;
    }

    public static function queue_product($id)
    {
        $id = (int) $id;
        if ($id <= 0 || !in_array(get_post_type($id), array('product', 'product_variation'), true) || !self::connected()) return;
        if (get_post_type($id) === 'product_variation') $id = (int) wp_get_post_parent_id($id);
        $queue = get_option(self::QUEUE, array());
        $queue[$id] = current_action() === 'before_delete_post' || current_action() === 'wp_trash_post' ? 'delete' : 'update';
        update_option(self::QUEUE, $queue, false);
        // A short delay gathers the many hooks of one save (and bulk edits) into one request.
        if (!wp_next_scheduled('manova_push_queue')) wp_schedule_single_event(time() + 10, 'manova_push_queue');
    }

    public static function queue_variation($id) { self::queue_product(wp_get_post_parent_id($id) ?: $id); }

    public static function queue_object($product) { if (is_object($product)) self::queue_product($product->get_parent_id() ?: $product->get_id()); }

    public static function push_queue()
    {
        $queue = get_option(self::QUEUE, array());
        delete_option(self::QUEUE);
        if (!$queue || !self::connected()) return;
        foreach (array_chunk($queue, self::BATCH, true) as $chunk) {
            $products = array(); $deleted = array();
            foreach ($chunk as $id => $what) {
                $p = $what === 'delete' ? null : self::payload($id);
                if ($p && $p['visible']) $products[] = $p;
                else $deleted[] = (int) $id;
            }
            $result = self::api('POST', '/store/products', array('products' => $products, 'deleted' => $deleted));
            if (is_wp_error($result)) {
                self::fail($result);
                // Keep the changes for the next try.
                update_option(self::QUEUE, get_option(self::QUEUE, array()) + $chunk, false);
                if (!wp_next_scheduled('manova_push_queue')) wp_schedule_single_event(time() + 300, 'manova_push_queue');
                return;
            }
        }
        self::save(array('last_sync' => time()));
    }

    /* ---------- Orders ---------- */

    public static function routes()
    {
        // Public on purpose: lets the Manova panel check that the plugin is installed. It shows nothing about the shop.
        register_rest_route('manova/v1', '/ping', array('methods' => 'GET', 'permission_callback' => '__return_true',
            'callback' => function () { return array('plugin' => MANOVA_VERSION, 'connected' => self::connected()); }));
        if (!class_exists('WooCommerce')) return;
        // These are called only by Manova's servers: the permission check is the HMAC signature made with this shop's key.
        $manova = array(__CLASS__, 'from_manova');
        register_rest_route('manova/v1', '/order', array('methods' => 'POST', 'callback' => array(__CLASS__, 'order'), 'permission_callback' => $manova));
        register_rest_route('manova/v1', '/customer-orders', array('methods' => 'POST', 'callback' => array(__CLASS__, 'customer_orders'), 'permission_callback' => $manova));
        register_rest_route('manova/v1', '/payment-link', array('methods' => 'POST', 'callback' => array(__CLASS__, 'payment_link'), 'permission_callback' => $manova));
        register_rest_route('manova/v1', '/payment-status', array('methods' => 'POST', 'callback' => array(__CLASS__, 'payment_status'), 'permission_callback' => $manova));
        register_rest_route('manova/v1', '/settings', array('methods' => 'POST', 'callback' => array(__CLASS__, 'remote_settings'), 'permission_callback' => $manova));
        register_rest_route('manova/v1', '/coupon', array('methods' => 'POST', 'callback' => array(__CLASS__, 'cart_coupon'), 'permission_callback' => $manova));
    }

    private static function digits($value)
    {
        $value = strtr((string) $value, array('۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4', '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
            '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4', '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9'));
        return preg_replace('/\D+/', '', $value);
    }

    /** The permission check of Manova's calls: a valid signature, or a 401. */
    public static function from_manova(WP_REST_Request $request)
    {
        return self::signed($request) !== null ? true : new WP_Error('manova_unauthorized', 'unauthorized', array('status' => 401));
    }

    /** Only Manova can ask: an HMAC of the body with the key's secret, at most five minutes old. Returns the body, or null. */
    private static function signed(WP_REST_Request $request)
    {
        $secret = self::secret();
        $time = (string) $request->get_header('x_manova_timestamp');
        $signature = (string) $request->get_header('x_manova_signature');
        $body = $request->get_body();
        if ($secret === '' || !ctype_digit($time) || abs(time() - (int) $time) > 300 || !hash_equals(hash_hmac('sha256', $time . '.' . $body, $secret), $signature)) return null;
        $data = json_decode($body, true);
        return is_array($data) ? $data : array();
    }

    /** Only Manova can ask, and only with both numbers right. */
    public static function order(WP_REST_Request $request)
    {
        $data = self::signed($request);
        if ($data === null) return new WP_REST_Response(array('error' => 'unauthorized'), 401);
        $number = self::digits(isset($data['number']) ? $data['number'] : '');
        $user_id = isset($data['userId']) ? (int) $data['userId'] : 0;
        if ($user_id > 0) {
            // A customer Manova has proven (through this site's own signed token) is looking at their own account: no mobile number
            // needed, the order must belong to that account, and no number means their latest order. Only while the owner allows it.
            if (!self::identity_on()) return new WP_REST_Response(array('found' => false), 404);
            $order = self::member_order($user_id, $number);
            if (!$order) return new WP_REST_Response(array('found' => false), 404);
        } else {
            $phone = substr(self::digits(isset($data['phone']) ? $data['phone'] : ''), -10);
            if ($number === '' || strlen($phone) !== 10) return new WP_REST_Response(array('found' => false), 404);
            $order = self::find_order($number);
            if (!$order || !self::phone_matches($order, $phone)) return new WP_REST_Response(array('found' => false), 404);
        }
        $created = $order->get_date_created();
        $items = array();
        foreach ($order->get_items() as $item) $items[] = array('name' => $item->get_name(), 'qty' => (int) $item->get_quantity());
        $answer = array('number' => (string) $order->get_order_number(), 'status' => $order->get_status(),
            'status_label' => wc_get_order_status_name($order->get_status()),
            'date' => $created ? date_i18n(get_option('date_format'), $created->getTimestamp() + $created->getOffset()) : null,
            'date_iso' => $created ? $created->date('c') : null,
            'total' => trim(html_entity_decode(wp_strip_all_tags($order->get_formatted_order_total()), ENT_QUOTES, 'UTF-8')),
            'items' => $items, 'shipping' => $order->get_shipping_method(), 'tracking' => self::tracking($order),
            'url' => $order->get_view_order_url());
        return array('found' => true, 'order' => apply_filters('manova_order_answer', $answer, $order));
    }

    /**
     * The paid orders of one mobile number (for the shop owner's contact file in Manova): how many, how much, the latest few.
     * Only the totals and order numbers leave the shop, never names, addresses or items.
     */
    public static function customer_orders(WP_REST_Request $request)
    {
        $data = self::signed($request);
        if ($data === null) return new WP_REST_Response(array('error' => 'unauthorized'), 401);
        $phone = substr(self::digits(isset($data['phone']) ? $data['phone'] : ''), -10);
        if (strlen($phone) !== 10) return new WP_REST_Response(array('found' => false), 404);
        $args = array('limit' => 200, 'orderby' => 'date', 'order' => 'DESC', 'type' => 'shop_order', 'status' => array('processing', 'completed'), 'return' => 'objects');
        $hpos = class_exists('Automattic\WooCommerce\Utilities\OrderUtil') && \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled();
        if ($hpos) $args['field_query'] = array(array('field' => 'billing_phone', 'value' => $phone, 'compare' => 'LIKE'));
        else $args['meta_query'] = array(array('key' => '_billing_phone', 'value' => $phone, 'compare' => 'LIKE'));
        $count = 0; $total = 0.0; $latest = array();
        foreach (wc_get_orders($args) as $order) {
            if (!($order instanceof WC_Order) || $order instanceof WC_Order_Refund || !self::phone_matches($order, $phone)) continue;
            $count++;
            $total += (float) $order->get_total() - (float) $order->get_total_refunded();
            $created = $order->get_date_created();
            if (count($latest) < 5) $latest[] = array('number' => (string) $order->get_order_number(), 'date_iso' => $created ? $created->date('c') : null,
                'total' => (float) $order->get_total(), 'status' => $order->get_status());
        }
        return array('found' => $count > 0, 'count' => $count, 'total' => round($total, 2), 'currency' => get_woocommerce_currency(),
            'lastAt' => $count && $latest[0]['date_iso'] ? $latest[0]['date_iso'] : null, 'orders' => $latest);
    }

    /** An order of this customer account: the one with that number, or (no number) their most recent. */
    private static function member_order($user_id, $number)
    {
        if ($number !== '') {
            $order = self::find_order($number);
            return $order && (int) $order->get_customer_id() === (int) $user_id ? $order : null;
        }
        $orders = wc_get_orders(array('customer_id' => (int) $user_id, 'limit' => 1, 'orderby' => 'date', 'order' => 'DESC', 'type' => 'shop_order'));
        return $orders && $orders[0] instanceof WC_Order ? $orders[0] : null;
    }

    /** By the number the customer sees: the order id, or a custom number from a sequential-numbers plugin. */
    private static function find_order($number)
    {
        $order = apply_filters('manova_find_order', null, $number);
        if ($order instanceof WC_Order) return $order;
        $order = wc_get_order((int) $number);
        if ($order instanceof WC_Order && !($order instanceof WC_Order_Refund) && (string) $order->get_order_number() === $number) return $order;
        foreach (array('_order_number', '_order_number_formatted', '_alg_wc_custom_order_number') as $key) {
            // Only after the id lookup missed, and limited to one order: shops with custom numbering keep them in meta.
            $found = wc_get_orders(array('limit' => 1, 'meta_query' => array(array('key' => $key, 'value' => $number)))); // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
            if ($found && $found[0] instanceof WC_Order) return $found[0];
        }
        return null;
    }

    private static function phone_matches(WC_Order $order, $phone)
    {
        $phones = array($order->get_billing_phone(), method_exists($order, 'get_shipping_phone') ? $order->get_shipping_phone() : '',
            $order->get_meta('_billing_mobile'), $order->get_meta('billing_mobile'), $order->get_meta('_shipping_mobile'));
        foreach (apply_filters('manova_order_phones', $phones, $order) as $p) {
            $p = substr(self::digits($p), -10);
            if (strlen($p) === 10 && hash_equals($p, $phone)) return true;
        }
        return false;
    }

    /** The tracking code from the common shipment-tracking plugins and Iranian post plugins' fields. */
    private static function tracking(WC_Order $order)
    {
        $tracking = null;
        $items = $order->get_meta('_wc_shipment_tracking_items');
        if (is_array($items) && $items) {
            $last = end($items);
            if (!empty($last['tracking_number']))
                $tracking = array('code' => (string) $last['tracking_number'],
                    'carrier' => !empty($last['custom_tracking_provider']) ? $last['custom_tracking_provider'] : (isset($last['tracking_provider']) ? $last['tracking_provider'] : ''),
                    'url' => isset($last['custom_tracking_link']) ? $last['custom_tracking_link'] : '');
        }
        if (!$tracking) {
            foreach (array('_tracking_code', 'tracking_code', '_post_tracking_code', 'post_tracking_code', '_shipping_tracking_code', '_tracking_number',
                'tracking_number', 'post_barcode', '_post_barcode', '_aftership_tracking_number') as $key) {
                $code = trim((string) $order->get_meta($key));
                if ($code !== '') { $tracking = array('code' => $code, 'carrier' => '', 'url' => ''); break; }
            }
        }
        return apply_filters('manova_order_tracking', $tracking, $order);
    }

    /* ---------- Payments in the chat ---------- */

    /** The order made for a payment card (by its reference), newest first. */
    private static function payment_order($reference)
    {
        $found = wc_get_orders(array('limit' => 1, 'orderby' => 'date', 'order' => 'DESC', 'meta_key' => '_manova_payment', 'meta_value' => $reference)); // phpcs:ignore WordPress.DB.SlowDBQuery
        return $found && $found[0] instanceof WC_Order ? $found[0] : null;
    }

    private static function payment_answer(WC_Order $order)
    {
        return array('id' => $order->get_id(), 'number' => (string) $order->get_order_number(), 'status' => $order->get_status(), 'paid' => $order->is_paid(),
            'total_text' => trim(html_entity_decode(wp_strip_all_tags($order->get_formatted_order_total()), ENT_QUOTES, 'UTF-8')),
            'pay_url' => $order->get_checkout_payment_url());
    }

    /**
     * A customer opened a payment card in the chat: the pending order for it (made now, at today's prices), or the one made
     * earlier while it can still be paid.
     */
    public static function payment_link(WP_REST_Request $request)
    {
        $data = self::signed($request);
        if ($data === null) return new WP_REST_Response(array('error' => 'unauthorized'), 401);
        $reference = isset($data['reference']) ? preg_replace('/[^A-Za-z0-9]/', '', (string) $data['reference']) : '';
        if (strlen($reference) < 16) return new WP_REST_Response(array('error' => 'invalid', 'message' => 'reference'), 422);

        $order = self::payment_order($reference);
        if ($order && ($order->is_paid() || $order->needs_payment())) return array('order' => self::payment_answer($order));

        $items = isset($data['items']) && is_array($data['items']) ? array_slice($data['items'], 0, 10) : array();
        $order = wc_create_order(array('created_via' => 'manova'));
        if (is_wp_error($order)) return new WP_REST_Response(array('error' => 'failed', 'message' => $order->get_error_message()), 500);
        $added = 0;
        foreach ($items as $item) {
            if (!is_array($item)) continue;
            $product = wc_get_product(isset($item['id']) ? (int) $item['id'] : 0);
            $qty = max(1, min(20, isset($item['qty']) ? (int) $item['qty'] : 1));
            if (!$product || !$product->is_purchasable() || !$product->is_in_stock() || $product->is_type('variable') || !$product->has_enough_stock($qty)) continue;
            $order->add_product($product, $qty);
            $added++;
        }
        if (!$added) {
            $order->delete(true);
            return new WP_REST_Response(array('error' => 'unavailable', 'message' => __('These products cannot be bought right now.', 'manova-ai-sales-assistant')), 409);
        }
        $customer = isset($data['customer']) && is_array($data['customer']) ? $data['customer'] : array();
        $name = isset($customer['name']) ? sanitize_text_field($customer['name']) : '';
        if ($name !== '') {
            $parts = preg_split('/\s+/u', $name, 2);
            $order->set_billing_first_name($parts[0]);
            if (isset($parts[1])) $order->set_billing_last_name($parts[1]);
        }
        if (!empty($customer['phone'])) $order->set_billing_phone(sanitize_text_field($customer['phone']));
        if (!empty($customer['email']) && is_email($customer['email'])) $order->set_billing_email(sanitize_email($customer['email']));
        $order->update_meta_data('_manova_payment', $reference);
        $order->calculate_totals();
        $order->set_status('pending');
        $order->add_order_note(isset($data['note']) ? sanitize_text_field($data['note']) : 'Manova chat');
        $order->save();
        return array('order' => self::payment_answer($order));
    }

    public static function payment_status(WP_REST_Request $request)
    {
        $data = self::signed($request);
        if ($data === null) return new WP_REST_Response(array('error' => 'unauthorized'), 401);
        $reference = isset($data['reference']) ? preg_replace('/[^A-Za-z0-9]/', '', (string) $data['reference']) : '';
        $order = $reference !== '' ? self::payment_order($reference) : null;
        return $order ? array('order' => self::payment_answer($order)) : new WP_REST_Response(array('found' => false, 'error' => 'not_found'), 404);
    }

    /** Tells Manova when an order made from the chat is paid (or no longer is), so the card in the chat follows. */
    public static function payment_changed($order_id, $from, $to)
    {
        $order = wc_get_order($order_id);
        if (!$order instanceof WC_Order || !self::connected()) return;
        self::cart_paid($order, $to);
        self::order_report($order, $to);
        $reference = (string) $order->get_meta('_manova_payment');
        if ($reference === '') return;
        $paid = in_array($to, wc_get_is_paid_statuses(), true);
        if (!$paid && !in_array($to, array('cancelled', 'refunded', 'failed'), true)) return;
        $key = self::settings()['key'];
        wp_remote_post(rtrim(MANOVA_URL, '/') . '/api/v1/external/store/payments', array('timeout' => 8, 'blocking' => false,
            'headers' => array('Authorization' => 'Bearer ' . $key, 'Accept' => 'application/json', 'Content-Type' => 'application/json',
                'User-Agent' => 'Manova-WooCommerce/' . MANOVA_VERSION),
            'body' => wp_json_encode(array('reference' => $reference, 'order' => self::payment_answer($order)))));
    }

    /* ---------- Logged-in customers (off unless the shop owner turns it on) ---------- */

    private static function identity_on()
    {
        $s = self::settings();
        return !empty($s['identity']) && self::connected() && self::secret() !== '';
    }

    /** The store's id in the connection key ("mnv_<store>_<secret>"). */
    private static function store_ref()
    {
        $parts = explode('_', self::settings()['key']);
        return count($parts) === 3 ? $parts[1] : '';
    }

    private static function b64url($raw)
    {
        // Base64url of a signed token's parts, not obfuscation.
        return rtrim(strtr(base64_encode($raw), '+/', '-_'), '='); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
    }

    /**
     * A token for Manova saying who the logged-in customer is: `v1.<claims>.<signature>`. The signature is an HMAC with a key
     * derived from the store secret, so the secret itself is never used for it and never leaves the site, and Manova rejects a
     * token that is expired, from another store, or already used from another browser. It lives ten minutes.
     */
    private static function identity_for(WP_User $user)
    {
        $phone = '';
        foreach (array('billing_phone', 'billing_mobile', 'mobile', 'phone') as $meta) {
            $value = get_user_meta($user->ID, $meta, true);
            if (is_scalar($value) && self::digits($value) !== '') { $phone = self::digits($value); break; }
        }
        $name = trim(trim((string) get_user_meta($user->ID, 'billing_first_name', true)) . ' ' . trim((string) get_user_meta($user->ID, 'billing_last_name', true)));
        if ($name === '') $name = (string) $user->display_name;
        $claims = apply_filters('manova_identity_claims', array(
            'uid' => (string) $user->ID,
            'name' => function_exists('mb_substr') ? mb_substr($name, 0, 80) : substr($name, 0, 80),
            'email' => (string) $user->user_email,
            'phone' => $phone,
        ), $user);
        if (!is_array($claims) || empty($claims['uid'])) return null;
        // The filter may adjust what is told about the customer, never who signs it, when, or for how long.
        $now = time();
        $claims = array_merge($claims, array('sid' => self::store_ref(), 'iat' => $now, 'exp' => $now + 10 * MINUTE_IN_SECONDS, 'jti' => wp_generate_password(20, false, false)));
        $payload = self::b64url(wp_json_encode($claims, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        $key = hash_hmac('sha256', 'manova-identity-v1', self::secret());
        return 'v1.' . $payload . '.' . self::b64url(hash_hmac('sha256', 'v1.' . $payload, $key, true));
    }

    /**
     * Answers the widget on this site (same origin, with the customer's own cookies): their token, or null when nobody is
     * logged in. Never cached by the browser, a proxy or a page-cache plugin, and never part of a page's HTML.
     */
    public static function identity_token()
    {
        nocache_headers();
        header('Cache-Control: no-store, no-cache, must-revalidate, private, max-age=0');
        header('Vary: Cookie');
        // DONOTCACHEPAGE is the constant page-cache plugins look for, so it cannot carry this plugin's prefix.
        if (!defined('DONOTCACHEPAGE')) define('DONOTCACHEPAGE', true); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound
        $none = array('token' => null);
        if (!self::identity_on() || !is_user_logged_in()) wp_send_json($none);
        // Only this site's own pages may ask: a POST from the browser's own origin (cookies are not sent cross-site anyway).
        $method = isset($_SERVER['REQUEST_METHOD']) ? sanitize_text_field(wp_unslash($_SERVER['REQUEST_METHOD'])) : '';
        $fetch_site = isset($_SERVER['HTTP_SEC_FETCH_SITE']) ? sanitize_text_field(wp_unslash($_SERVER['HTTP_SEC_FETCH_SITE'])) : '';
        $origin = isset($_SERVER['HTTP_ORIGIN']) ? esc_url_raw(wp_unslash($_SERVER['HTTP_ORIGIN'])) : '';
        // The site's own address, or the address this very request was served on (a shop reachable on more than one domain).
        $served_on = isset($_SERVER['HTTP_HOST']) ? sanitize_text_field(wp_unslash($_SERVER['HTTP_HOST'])) : '';
        $own_hosts = array(wp_parse_url(home_url(), PHP_URL_HOST), wp_parse_url('https://' . $served_on, PHP_URL_HOST));
        if ($method !== 'POST' || ($fetch_site !== '' && !in_array($fetch_site, array('same-origin', 'none'), true))
            || ($origin !== '' && !in_array(wp_parse_url($origin, PHP_URL_HOST), $own_hosts, true))) wp_send_json($none);
        $user = wp_get_current_user();
        wp_send_json(array('token' => $user && $user->exists() ? self::identity_for($user) : null));
    }

    private static function hint_cookie($value, $expires)
    {
        if (headers_sent()) return;
        setcookie('manova_li', $value, array('expires' => $expires, 'path' => COOKIEPATH ? COOKIEPATH : '/', 'domain' => COOKIE_DOMAIN ? COOKIE_DOMAIN : '',
            'secure' => is_ssl(), 'httponly' => false, 'samesite' => 'Lax'));
    }

    /** A plain "someone is logged in" flag (no data in it) for the widget, kept in step with WordPress's own login. */
    public static function login_hint()
    {
        if (!self::identity_on()) return;
        $set = isset($_COOKIE['manova_li']) && sanitize_text_field(wp_unslash($_COOKIE['manova_li'])) === '1';
        if (is_user_logged_in() && !$set) self::hint_cookie('1', time() + 14 * DAY_IN_SECONDS);
        elseif (!is_user_logged_in() && $set) self::hint_cookie('', time() - DAY_IN_SECONDS);
    }

    public static function clear_login_hint()
    {
        if (isset($_COOKIE['manova_li'])) self::hint_cookie('', time() - DAY_IN_SECONDS);
    }

    /** Suggested text for the site's privacy policy (Settings › Privacy › Policy Guide). */
    public static function privacy_policy_text()
    {
        if (!function_exists('wp_add_privacy_policy_content')) return;
        $text = '<h2>' . esc_html__('Manova AI Sales Assistant', 'manova-ai-sales-assistant') . '</h2>'
            . '<p>' . esc_html__('This site uses the Manova chat assistant (manova.ir). What visitors type in the chat is sent to Manova to be answered by the assistant or by our support team.', 'manova-ai-sales-assistant') . '</p>'
            . '<p>' . esc_html__('If you are logged in and the store owner has turned on “Tell Manova who logged-in customers are”, the plugin gives the chat a short-lived signed token with your user ID, name, email address and mobile number. Manova uses it so our support team can see who they are talking to, and so you can ask about your orders without typing your mobile number. It is not used for advertising. Manova keeps it until a year after you were last seen in the chat, or until you ask the store to delete it.', 'manova-ai-sales-assistant') . '</p>'
            . '<p>' . esc_html__('To keep a conversation going between page views, the chat stores a random visitor ID and a random device key in the visitor’s browser (local storage, not cookies). They contain no personal data.', 'manova-ai-sales-assistant') . '</p>'
            . '<p>' . esc_html__('If the store has turned on abandoned cart reminders, once you type your mobile number at checkout and leave the box “Text me a reminder if I don’t finish my order” ticked, the store sends your mobile number, first name and the names and total of the products in your cart to Manova. If the order is not paid, Manova texts you up to three reminders on the store’s behalf, with a link that puts the same cart back, and stops as soon as it is paid. Untick the box, or reply 11 to a reminder, and no more are sent. The cart is kept for 7 days.', 'manova-ai-sales-assistant') . '</p>'
            . '<p>' . esc_html__('The plugin sets a cookie named manova_li (it only says that someone is logged in, and holds no personal data) for up to 14 days.', 'manova-ai-sales-assistant') . '</p>'
            . '<p>' . esc_html__('After you use the chat, it sets a cookie named manova_touch on this site for 7 days with the conversation’s ID and the time (no personal data). If you place an order in that time, the order’s number and total are sent to Manova so the store can see which sales the assistant helped with.', 'manova-ai-sales-assistant') . '</p>';
        wp_add_privacy_policy_content('Manova AI Sales Assistant', wp_kses_post($text));
    }

    /* ---------- Abandoned cart reminders (off unless the owner turns them on in the Manova panel) ---------- */

    const CART_TABLE = 'manova_carts';
    const CART_DAYS = 7;

    private static function recovery_on()
    {
        return self::connected() && self::settings()['recovery'] && class_exists('WooCommerce');
    }

    /** Where carts are kept so a link can put them back (dropped with the plugin; rows older than 7 days are removed). */
    private static function cart_table()
    {
        global $wpdb;
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        $table = $wpdb->prefix . self::CART_TABLE;
        dbDelta("CREATE TABLE {$table} (
            token varchar(40) NOT NULL,
            items longtext NOT NULL,
            coupon varchar(40) NOT NULL DEFAULT '',
            created datetime NOT NULL,
            PRIMARY KEY  (token),
            KEY created (created)
        ) " . $wpdb->get_charset_collate() . ';');
    }

    /** Manova tells the shop right away when the owner turns reminders on or off. */
    public static function remote_settings(WP_REST_Request $request)
    {
        $data = self::signed($request);
        self::save(array('recovery' => !empty($data['recovery'])));
        return array('ok' => true, 'recovery' => self::settings()['recovery']);
    }

    private static function cart_label()
    {
        return __('Text me a reminder if I don’t finish my order', 'manova-ai-sales-assistant');
    }

    /** The classic checkout: the box right under the phone number, ticked. */
    public static function checkout_field($fields)
    {
        if (!self::recovery_on() || !isset($fields['billing'])) return $fields;
        $phone = isset($fields['billing']['billing_phone']['priority']) ? (int) $fields['billing']['billing_phone']['priority'] : 100;
        $fields['billing']['manova_sms_reminder'] = array('type' => 'checkbox', 'label' => self::cart_label(), 'required' => false,
            'default' => 1, 'priority' => $phone + 1, 'class' => array('form-row-wide'));
        return $fields;
    }

    /** The block checkout (WooCommerce 8.9+): the same box, in the contact section. */
    public static function block_checkout_field()
    {
        if (!self::recovery_on() || !function_exists('woocommerce_register_additional_checkout_field')) return;
        woocommerce_register_additional_checkout_field(array('id' => 'manova/sms-reminder', 'label' => self::cart_label(),
            'location' => 'contact', 'type' => 'checkbox'));
    }

    public static function cart_script()
    {
        if (!self::recovery_on() || !function_exists('is_checkout') || !is_checkout() || is_wc_endpoint_url('order-received')) return;
        wp_enqueue_script('manova-cart', plugins_url('assets/cart.js', MANOVA_FILE), array(), MANOVA_VERSION, array('in_footer' => true));
        wp_localize_script('manova-cart', 'manovaCart', array('ajax' => admin_url('admin-ajax.php'), 'nonce' => wp_create_nonce('manova_cart')));
    }

    /** "IRT" toman, "IRR" rial, "IRHT"/"IRHR" thousands of them: the cart total in toman, or null in any other currency. */
    private static function toman($amount)
    {
        $rates = array('IRT' => 1, 'IRR' => 0.1, 'IRHT' => 1000, 'IRHR' => 100);
        $currency = function_exists('get_woocommerce_currency') ? get_woocommerce_currency() : '';
        return isset($rates[$currency]) ? (int) round((float) $amount * $rates[$currency]) : null;
    }

    /**
     * The checkout page's script says a mobile number was typed (and whether the box is ticked): the cart is kept under
     * a random token, and Manova is told what is in it. The same cart keeps its token until an order is made from it.
     */
    public static function cart_seen()
    {
        check_ajax_referer('manova_cart', 'nonce');
        if (!self::recovery_on() || !WC()->cart || WC()->cart->is_empty()) wp_send_json(array('ok' => false));
        $phone = isset($_POST['phone']) ? self::digits(sanitize_text_field(wp_unslash($_POST['phone']))) : '';
        if (!preg_match('/^(0098|98|0)?9\d{9}$/', $phone)) wp_send_json(array('ok' => false));
        $consent = !empty($_POST['consent']) && sanitize_text_field(wp_unslash($_POST['consent'])) === '1';
        $name = isset($_POST['name']) ? sanitize_text_field(wp_unslash($_POST['name'])) : '';
        $name = function_exists('mb_substr') ? mb_substr($name, 0, 80) : substr($name, 0, 80);

        $token = (string) WC()->session->get('manova_cart_token');
        if (!preg_match('/^[A-Za-z0-9]{20}$/', $token)) {
            $token = wp_generate_password(20, false, false);
            WC()->session->set('manova_cart_token', $token);
        }
        $keep = array();
        $names = array();
        foreach (WC()->cart->get_cart() as $line) {
            $keep[] = array('product_id' => (int) $line['product_id'], 'variation_id' => (int) $line['variation_id'],
                'quantity' => (int) $line['quantity'], 'variation' => isset($line['variation']) && is_array($line['variation']) ? $line['variation'] : array());
            $product = isset($line['data']) && is_object($line['data']) ? $line['data'] : null;
            $names[] = array('name' => $product ? self::plain($product->get_name(), 160) : '#' . (int) $line['product_id'], 'qty' => (int) $line['quantity']);
        }
        global $wpdb;
        $table = $wpdb->prefix . self::CART_TABLE;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table, written on purpose.
        $wpdb->query($wpdb->prepare("INSERT INTO {$table} (token, items, coupon, created) VALUES (%s, %s, '', %s) ON DUPLICATE KEY UPDATE items = VALUES(items)", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
            $token, wp_json_encode($keep), current_time('mysql', true)));
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $wpdb->query($wpdb->prepare("DELETE FROM {$table} WHERE created < %s", gmdate('Y-m-d H:i:s', time() - self::CART_DAYS * DAY_IN_SECONDS))); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared

        // Only when something changed: the number, the box or the cart.
        $report = array('token' => $token, 'phone' => $phone, 'name' => $name, 'consent' => $consent, 'items' => $names,
            'total' => self::toman(WC()->cart->get_total('edit')), 'restoreUrl' => add_query_arg('manova_cart', $token, home_url('/')));
        $hash = md5(wp_json_encode($report));
        if (WC()->session->get('manova_cart_hash') !== $hash) {
            WC()->session->set('manova_cart_hash', $hash);
            wp_remote_post(rtrim(MANOVA_URL, '/') . '/api/v1/external/store/carts', array('timeout' => 8, 'blocking' => false,
                'headers' => array('Authorization' => 'Bearer ' . self::settings()['key'], 'Accept' => 'application/json', 'Content-Type' => 'application/json',
                    'User-Agent' => 'Manova-WooCommerce/' . MANOVA_VERSION),
                'body' => wp_json_encode($report)));
        }
        wp_send_json(array('ok' => true));
    }

    /** The link in a reminder: the same products back in the cart (with the reminder's coupon), then checkout. */
    public static function cart_restore()
    {
        if (!isset($_GET['manova_cart']) || !function_exists('WC') || is_admin() || wp_doing_ajax()) return; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- a link from a text message; the random token is the key.
        if (!WC()->cart && function_exists('wc_load_cart')) wc_load_cart();
        if (!WC()->cart || !WC()->session) return;
        $token = sanitize_text_field(wp_unslash($_GET['manova_cart'])); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        if (!preg_match('/^[A-Za-z0-9]{20}$/', $token)) return;
        global $wpdb;
        $table = $wpdb->prefix . self::CART_TABLE;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $row = $wpdb->get_row($wpdb->prepare("SELECT items, coupon FROM {$table} WHERE token = %s", $token)); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        if (!$row) { wp_safe_redirect(wc_get_cart_url()); exit; }
        if (WC()->session && !WC()->session->has_session()) WC()->session->set_customer_session_cookie(true);
        WC()->cart->empty_cart();
        $items = json_decode($row->items, true);
        foreach (is_array($items) ? $items : array() as $item)
            WC()->cart->add_to_cart((int) $item['product_id'], max(1, (int) $item['quantity']), (int) $item['variation_id'], is_array($item['variation']) ? $item['variation'] : array());
        if ($row->coupon !== '' && !WC()->cart->has_discount($row->coupon)) WC()->cart->apply_coupon($row->coupon);
        WC()->session->set('manova_cart_token', $token);
        wp_safe_redirect(WC()->cart->is_empty() ? wc_get_cart_url() : wc_get_checkout_url());
        exit;
    }

    /** Manova asks for the reminder's discount: one coupon per cart, for one use, ending after the owner's hours. */
    public static function cart_coupon(WP_REST_Request $request)
    {
        $data = self::signed($request);
        $token = isset($data['token']) ? (string) $data['token'] : '';
        $percent = isset($data['percent']) ? (int) $data['percent'] : 0;
        $hours = isset($data['hours']) ? (int) $data['hours'] : 0;
        if (!preg_match('/^[A-Za-z0-9]{20}$/', $token) || $percent < 1 || $percent > 90 || $hours < 1 || $hours > 720)
            return new WP_REST_Response(array('error' => 'bad_request'), 400);
        global $wpdb;
        $table = $wpdb->prefix . self::CART_TABLE;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $row = $wpdb->get_row($wpdb->prepare("SELECT coupon FROM {$table} WHERE token = %s", $token)); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        if (!$row) return new WP_REST_Response(array('error' => 'not_found'), 404);
        if ($row->coupon !== '') return array('code' => $row->coupon);
        $code = 'MNV-' . strtoupper(wp_generate_password(6, false, false));
        $coupon = new WC_Coupon();
        $coupon->set_code($code);
        $coupon->set_discount_type('percent');
        $coupon->set_amount($percent);
        $coupon->set_usage_limit(1);
        $coupon->set_date_expires(time() + $hours * HOUR_IN_SECONDS);
        $coupon->set_description(__('Made by Manova for an abandoned cart reminder.', 'manova-ai-sales-assistant'));
        $coupon->save();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $wpdb->update($table, array('coupon' => $code), array('token' => $token));
        return array('code' => $code);
    }

    /** The order made from this cart remembers its token; the next cart gets a new one. */
    public static function cart_on_order($order)
    {
        if (!$order instanceof WC_Order || !WC()->session) return;
        $token = (string) WC()->session->get('manova_cart_token');
        if (!preg_match('/^[A-Za-z0-9]{20}$/', $token)) return;
        $order->update_meta_data('_manova_cart', $token);
        if (!doing_action('woocommerce_checkout_create_order')) $order->save();
        WC()->session->set('manova_cart_token', null);
        WC()->session->set('manova_cart_hash', null);
    }

    /** Paid: Manova stops the reminders for this cart (and counts it as recovered if one went out). */
    private static function cart_paid(WC_Order $order, $to)
    {
        $token = (string) $order->get_meta('_manova_cart');
        if ($token === '' || !in_array($to, wc_get_is_paid_statuses(), true)) return;
        wp_remote_post(rtrim(MANOVA_URL, '/') . '/api/v1/external/store/carts/ordered', array('timeout' => 8, 'blocking' => false,
            'headers' => array('Authorization' => 'Bearer ' . self::settings()['key'], 'Accept' => 'application/json', 'Content-Type' => 'application/json',
                'User-Agent' => 'Manova-WooCommerce/' . MANOVA_VERSION),
            'body' => wp_json_encode(array('token' => $token, 'total' => self::toman($order->get_total('edit')), 'order' => (string) $order->get_id()))));
    }

    /* ---------- «فروش همراه با دستیار»: orders after a chat ---------- */

    /**
     * The chat leaves a cookie (manova_touch: the conversation's id, a time, and whether a product card was opened) on this
     * site for 7 days. It is kept with the order so that, once paid, Manova can count the sale for the shop owner's report.
     */
    public static function touch_on_order($order)
    {
        if (!$order instanceof WC_Order || !self::connected() || empty($_COOKIE['manova_touch'])) return;
        $touch = sanitize_text_field(wp_unslash($_COOKIE['manova_touch']));
        if (!preg_match('/^[0-9a-f-]{36}\.\d{9,11}\.[cp]$/i', $touch)) return;
        $order->update_meta_data('_manova_touch', $touch);
        if (!doing_action('woocommerce_checkout_create_order')) $order->save();
    }

    /** Paid: tells Manova once. Refunded or cancelled after that: tells it to stop counting the order. */
    private static function order_report(WC_Order $order, $to)
    {
        $touch = (string) $order->get_meta('_manova_touch');
        $reported = (string) $order->get_meta('_manova_reported');
        $paid = in_array($to, wc_get_is_paid_statuses(), true);
        if ($paid && $touch !== '' && $reported === '') {
            $body = array('order' => (string) $order->get_id(), 'number' => (string) $order->get_order_number(),
                'total' => self::toman($order->get_total('edit')), 'status' => 'paid', 'touch' => $touch);
        } elseif (in_array($to, array('refunded', 'cancelled'), true) && ($reported === 'paid' || $order->get_meta('_manova_cart') !== '' || $order->get_meta('_manova_payment') !== '')) {
            $body = array('order' => (string) $order->get_id(), 'status' => 'refunded');
        } else {
            return;
        }
        if ($body['status'] === 'paid' && $body['total'] === null) return; // a currency Manova cannot read in toman
        $order->update_meta_data('_manova_reported', $body['status']);
        $order->save_meta_data();
        wp_remote_post(rtrim(MANOVA_URL, '/') . '/api/v1/external/store/orders', array('timeout' => 8, 'blocking' => false,
            'headers' => array('Authorization' => 'Bearer ' . self::settings()['key'], 'Accept' => 'application/json', 'Content-Type' => 'application/json',
                'User-Agent' => 'Manova-WooCommerce/' . MANOVA_VERSION),
            'body' => wp_json_encode($body)));
    }

    /* ---------- The widget ---------- */

    public static function widget()
    {
        $s = self::settings();
        if (!$s['widget'] || !preg_match('/^pk_[A-Za-z0-9]{32}$/', $s['public_key'])) return;
        $src = self::https_url($s['widget_url']) ?: rtrim(MANOVA_URL, '/') . '/widget.js';
        // The widget is the Manova service itself and versions itself on its server, so no version is added here.
        wp_enqueue_script('manova-widget', $src, array(), null, array('in_footer' => true, 'strategy' => 'async')); // phpcs:ignore WordPress.WP.EnqueuedResourceParameters.MissingVersion
    }

    /** The widget finds its assistant by the data-bot attribute on its own script tag. */
    public static function widget_tag($tag, $handle)
    {
        if ($handle !== 'manova-widget') return $tag;
        $key = self::settings()['public_key'];
        $attributes = ' data-bot="' . esc_attr($key) . '"';
        // The same for every visitor (so a cached page stays correct): only where to ask, never a token or a name.
        if (self::identity_on()) $attributes .= ' data-identity-url="' . esc_attr(wp_make_link_relative(admin_url('admin-ajax.php')) . '?action=manova_identity') . '"';
        return str_replace(' src=', $attributes . ' src=', $tag);
    }

    /* ---------- Admin ---------- */


    public static function menu()
    {
        $render = array(__CLASS__, 'page');
        $title = __('Manova Assistant', 'manova-ai-sales-assistant');
        if (class_exists('WooCommerce')) add_submenu_page('woocommerce', $title, $title, 'manage_woocommerce', 'manova', $render);
        else add_options_page($title, $title, 'manage_options', 'manova', $render);
    }

    public static function admin_assets($hook)
    {
        if (strpos((string) $hook, 'manova') === false) return;
        $base = plugin_dir_url(MANOVA_FILE) . 'assets/';
        wp_enqueue_style('manova-admin', $base . 'admin.css', array(), MANOVA_VERSION);
        wp_enqueue_script('manova-admin', $base . 'admin.js', array(), MANOVA_VERSION, array('in_footer' => true, 'strategy' => 'defer'));
        wp_localize_script('manova-admin', 'manovaAdmin', array('confirmDisconnect' => __('Disconnect this site from Manova? The chat widget will be removed from the site.', 'manova-ai-sales-assistant')));
    }

    private static function page_url(array $args = array())
    {
        return add_query_arg(array_merge(array('page' => 'manova'), $args), admin_url(class_exists('WooCommerce') ? 'admin.php' : 'options-general.php'));
    }

    public static function action_links($links)
    {
        array_unshift($links, '<a href="' . esc_url(self::page_url()) . '">' . esc_html__('Settings', 'manova-ai-sales-assistant') . '</a>');
        return $links;
    }

    /** Every admin action: the right capability and this form's nonce, before anything in $_POST is read. */
    private static function guard($action)
    {
        if (!current_user_can(class_exists('WooCommerce') ? 'manage_woocommerce' : 'manage_options'))
            wp_die(esc_html__('You do not have permission to do this.', 'manova-ai-sales-assistant'), 403);
        check_admin_referer($action);
    }

    public static function handle_connect()
    {
        self::guard('manova_connect');
        $key = isset($_POST['manova_key']) ? trim(sanitize_text_field(wp_unslash($_POST['manova_key']))) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- checked in guard()
        if (!preg_match('/^mnv_[0-9a-f]{32}_[A-Za-z0-9]{40}$/', $key)) {
            wp_safe_redirect(self::page_url(array('manova' => 'bad-key'))); exit;
        }
        $result = self::connect($key);
        if (is_wp_error($result)) {
            self::fail($result);
            wp_safe_redirect(self::page_url(array('manova' => 'failed'))); exit;
        }
        self::start_sync();
        // The first pages right away, so the owner sees products arrive; WP-Cron sends the rest.
        $until = microtime(true) + 12;
        while (microtime(true) < $until && self::sync_batch()) wp_clear_scheduled_hook('manova_sync_batch');
        if (get_option(self::SYNC)) { wp_schedule_single_event(time(), 'manova_sync_batch'); spawn_cron(); }
        wp_safe_redirect(self::page_url(array('manova' => 'connected'))); exit;
    }

    public static function handle_resync()
    {
        self::guard('manova_resync');
        self::start_sync();
        spawn_cron();
        wp_safe_redirect(self::page_url(array('manova' => 'syncing'))); exit;
    }

    public static function handle_widget()
    {
        self::guard('manova_widget');
        self::save(array('widget' => !empty($_POST['manova_widget']))); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- checked in guard()
        wp_safe_redirect(self::page_url(array('manova' => 'saved'))); exit;
    }

    public static function handle_identity()
    {
        self::guard('manova_identity');
        self::save(array('identity' => !empty($_POST['manova_identity']))); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- checked in guard()
        wp_safe_redirect(self::page_url(array('manova' => 'saved'))); exit;
    }

    public static function handle_disconnect()
    {
        self::guard('manova_disconnect');
        delete_option(self::OPTION); delete_option(self::SYNC); delete_option(self::QUEUE);
        wp_clear_scheduled_hook('manova_sync_batch'); wp_clear_scheduled_hook('manova_push_queue'); wp_clear_scheduled_hook('manova_daily_sync'); wp_clear_scheduled_hook('manova_refresh');
        wp_safe_redirect(self::page_url(array('manova' => 'disconnected'))); exit;
    }

    private static function form_start($action)
    {
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
        wp_nonce_field($action);
        echo '<input type="hidden" name="action" value="' . esc_attr($action) . '">';
    }

    public static function page()
    {
        $s = self::settings();
        $sync = get_option(self::SYNC);
        // Only picks which message to show after a redirect from one of the actions above; nothing is changed.
        $notice = isset($_GET['manova']) ? sanitize_key(wp_unslash($_GET['manova'])) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        $notices = array(
            'connected' => array('success', is_array($sync)
                ? __('Your store is connected to Manova. The chat widget is live and the rest of your products are syncing in the background.', 'manova-ai-sales-assistant')
                : __('Your store is connected to Manova. The chat widget is live and your products are synced.', 'manova-ai-sales-assistant')),
            'bad-key' => array('error', __('That connection key is not valid. Copy it again from the Manova panel (the “Store” section of your assistant).', 'manova-ai-sales-assistant')),
            /* translators: %s: the error Manova or the network returned. */
            'failed' => array('error', sprintf(__('Could not connect: %s', 'manova-ai-sales-assistant'), $s['last_error'])),
            'syncing' => array('info', __('Product sync started. It takes a few minutes.', 'manova-ai-sales-assistant')),
            'saved' => array('success', __('Saved.', 'manova-ai-sales-assistant')),
            'disconnected' => array('success', __('This site is disconnected from Manova.', 'manova-ai-sales-assistant')),
        );
        $panel = rtrim(MANOVA_URL, '/') . '/workspace/site';
        ?>
        <div class="wrap manova">
            <div class="mv-head"><img src="<?php echo esc_url(plugin_dir_url(MANOVA_FILE) . 'assets/logo.svg'); ?>" width="36" height="36" alt=""><h1><?php esc_html_e('Manova AI Sales Assistant', 'manova-ai-sales-assistant'); ?></h1></div>
            <?php if (isset($notices[$notice])) : ?>
                <div class="notice notice-<?php echo esc_attr($notices[$notice][0]); ?> is-dismissible"><p><?php echo esc_html($notices[$notice][1]); ?></p></div>
            <?php endif; ?>

            <?php if (!self::connected()) : ?>
                <div class="mv-card">
                    <h2><?php esc_html_e('Connect to Manova', 'manova-ai-sales-assistant'); ?></h2>
                    <p class="mv-muted"><?php esc_html_e('With one key, the Manova assistant is installed on your site, knows your products and live prices, and customers can ask where their order is right in the chat.', 'manova-ai-sales-assistant'); ?></p>
                    <ol>
                        <li><?php
                            /* translators: %s: link to the Manova panel. */
                            echo wp_kses_post(sprintf(esc_html__('Open your site assistant in the %s and go to the “Store” section.', 'manova-ai-sales-assistant'),
                                '<a href="' . esc_url($panel) . '" target="_blank" rel="noopener">' . esc_html__('Manova panel', 'manova-ai-sales-assistant') . '</a>'));
                        ?></li>
                        <li><?php esc_html_e('Click “Create connection key” and copy the key.', 'manova-ai-sales-assistant'); ?></li>
                        <li><?php esc_html_e('Paste the key here and click “Connect”.', 'manova-ai-sales-assistant'); ?></li>
                    </ol>
                    <?php self::form_start('manova_connect'); ?>
                        <p><input class="mv-key" name="manova_key" placeholder="mnv_..." autocomplete="off" required aria-label="<?php esc_attr_e('Connection key', 'manova-ai-sales-assistant'); ?>"></p>
                        <p><button class="button button-primary mv-btn" type="submit"><?php esc_html_e('Connect', 'manova-ai-sales-assistant'); ?></button></p>
                    </form>
                    <p class="mv-muted mv-small"><?php
                        /* translators: %s: link to the Manova privacy policy. */
                        echo wp_kses_post(sprintf(esc_html__('Connecting sends your products and site address to Manova, as described in the %s.', 'manova-ai-sales-assistant'),
                            '<a href="https://manova.ir/privacy" target="_blank" rel="noopener">' . esc_html__('privacy policy', 'manova-ai-sales-assistant') . '</a>'));
                    ?></p>
                    <?php if ($s['last_error']) : ?><p class="mv-err"><?php echo esc_html(sprintf(/* translators: %s: error message. */ __('Last error: %s', 'manova-ai-sales-assistant'), $s['last_error'])); ?></p><?php endif; ?>
                </div>
            <?php else : ?>
                <div class="mv-card">
                    <h2><?php echo esc_html(sprintf(/* translators: %s: the assistant's name. */ __('Connected to the assistant “%s”', 'manova-ai-sales-assistant'), $s['bot_name'])); ?> <span class="mv-ok"><?php esc_html_e('Active', 'manova-ai-sales-assistant'); ?></span></h2>
                    <div class="mv-stats">
                        <div class="mv-stat"><span class="mv-muted"><?php esc_html_e('Products synced', 'manova-ai-sales-assistant'); ?></span><b><?php echo esc_html(number_format_i18n((int) $s['products'])); ?></b></div>
                        <div class="mv-stat"><span class="mv-muted"><?php esc_html_e('Last sync', 'manova-ai-sales-assistant'); ?></span><b class="mv-sm"><?php
                            /* translators: %s: a time span such as "5 mins". */
                            echo $s['last_sync'] ? esc_html(sprintf(__('%s ago', 'manova-ai-sales-assistant'), human_time_diff((int) $s['last_sync']))) : '&mdash;';
                        ?></b></div>
                        <div class="mv-stat"><span class="mv-muted"><?php esc_html_e('Order tracking in the chat', 'manova-ai-sales-assistant'); ?></span><b class="mv-sm"><?php
                            echo $s['orders'] ? esc_html__('On', 'manova-ai-sales-assistant') : esc_html__('Off (change it in the Manova panel)', 'manova-ai-sales-assistant');
                        ?></b></div>
                    </div>
                    <?php if (is_array($sync)) : ?>
                        <p class="mv-muted"><?php echo esc_html(sprintf(/* translators: %s: number of products. */ __('Sync in progress: %s products sent so far. Refresh this page later.', 'manova-ai-sales-assistant'), number_format_i18n((int) $sync['sent']))); ?></p>
                    <?php endif; ?>
                    <?php if ($s['last_error']) : ?><p class="mv-err"><?php echo esc_html(sprintf(/* translators: %s: error message. */ __('Last error: %s', 'manova-ai-sales-assistant'), $s['last_error'])); ?></p><?php endif; ?>
                    <?php self::form_start('manova_widget'); ?>
                        <label><input type="checkbox" name="manova_widget" value="1" class="mv-autosubmit" <?php checked($s['widget']); ?>> <?php esc_html_e('Show the chat widget on every page of the site', 'manova-ai-sales-assistant'); ?></label>
                        <noscript><button class="button" type="submit"><?php esc_html_e('Save', 'manova-ai-sales-assistant'); ?></button></noscript>
                    </form>
                    <?php self::form_start('manova_identity'); ?>
                        <label><input type="checkbox" name="manova_identity" value="1" class="mv-autosubmit" <?php checked($s['identity']); ?>> <?php esc_html_e('Tell Manova who logged-in customers are', 'manova-ai-sales-assistant'); ?></label>
                        <p class="mv-muted mv-small"><?php esc_html_e('Off by default. When on, a customer who is logged in on your site is shown to your support team by name, email and mobile number, and can ask where their order is without typing their mobile number. The details travel in a short-lived signed token that only your site can make, and are kept by Manova until a year after the customer was last seen. Describe this in your privacy policy (a suggested text is in Settings › Privacy).', 'manova-ai-sales-assistant'); ?></p>
                        <noscript><button class="button" type="submit"><?php esc_html_e('Save', 'manova-ai-sales-assistant'); ?></button></noscript>
                    </form>
                    <?php if (current_user_can('update_plugins')) : ?>
                        <p class="mv-muted mv-small"><?php
                            /* translators: %s: link to the Plugins screen. */
                            echo wp_kses_post(sprintf(esc_html__('Tip: to get new versions automatically, click “Enable auto-updates” next to this plugin on the %s.', 'manova-ai-sales-assistant'),
                                '<a href="' . esc_url(admin_url('plugins.php')) . '">' . esc_html__('Plugins screen', 'manova-ai-sales-assistant') . '</a>'));
                        ?></p>
                    <?php endif; ?>
                    <div class="mv-row">
                        <?php self::form_start('manova_resync'); ?>
                            <button class="button" type="submit"><?php esc_html_e('Sync again', 'manova-ai-sales-assistant'); ?></button>
                        </form>
                        <?php if ($s['panel_url']) : ?><a class="button button-primary mv-btn" href="<?php echo esc_url($s['panel_url']); ?>" target="_blank" rel="noopener"><?php esc_html_e('Open the Manova panel', 'manova-ai-sales-assistant'); ?></a><?php endif; ?>
                        <?php self::form_start('manova_disconnect'); ?>
                            <button class="button-link mv-danger mv-confirm" type="submit"><?php esc_html_e('Disconnect', 'manova-ai-sales-assistant'); ?></button>
                        </form>
                    </div>
                </div>
            <?php endif; ?>
        </div>
        <?php
    }
}

Manova_Plugin::init();

register_deactivation_hook(__FILE__, function () {
    wp_clear_scheduled_hook('manova_sync_batch');
    wp_clear_scheduled_hook('manova_push_queue');
    wp_clear_scheduled_hook('manova_daily_sync');
    wp_clear_scheduled_hook('manova_refresh');
});
