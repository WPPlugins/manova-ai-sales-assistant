<?php
/**
 * Plugin Name:       Manova AI Sales Assistant
 * Plugin URI:        https://manova.ir/sales-assistant
 * Description:       Connects your WooCommerce store to the Manova AI sales and support assistant: installs the chat widget, keeps products, prices and stock in sync, lets customers track their orders and pay for products right in the chat.
 * Version:           1.3.1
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

define('MANOVA_VERSION', '1.3.1');
define('MANOVA_FILE', __FILE__);
if (!defined('MANOVA_URL')) define('MANOVA_URL', 'https://manova.ir');

/**
 * Everything the plugin does, in one place:
 * - keeps the connection key from the Manova panel and introduces the shop to Manova with it;
 * - prints the chat widget on every page of the site;
 * - sends the products (a full sync in batches through WP-Cron, then every change as it happens);
 * - answers Manova's signed "where is this order?" question, only when the order number and the buyer's mobile match;
 * - turns a payment card from the chat into a pending order the customer pays on this shop's own checkout, and tells
 *   Manova when it is paid.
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
        add_action('admin_post_manova_disconnect', array(__CLASS__, 'handle_disconnect'));
        add_action('rest_api_init', array(__CLASS__, 'routes'));
        add_action('woocommerce_order_status_changed', array(__CLASS__, 'payment_changed'), 10, 3);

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
        return wp_parse_args(is_array($s) ? $s : array(), array('key' => '', 'public_key' => '', 'bot_name' => '', 'widget' => true,
            'connected_at' => 0, 'panel_url' => '', 'widget_url' => '', 'orders' => true, 'products' => 0, 'last_error' => '', 'last_sync' => 0,
            'reported' => ''));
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
            'reported' => MANOVA_VERSION));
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
        // These three are called only by Manova's servers: the permission check is the HMAC signature made with this shop's key.
        $manova = array(__CLASS__, 'from_manova');
        register_rest_route('manova/v1', '/order', array('methods' => 'POST', 'callback' => array(__CLASS__, 'order'), 'permission_callback' => $manova));
        register_rest_route('manova/v1', '/payment-link', array('methods' => 'POST', 'callback' => array(__CLASS__, 'payment_link'), 'permission_callback' => $manova));
        register_rest_route('manova/v1', '/payment-status', array('methods' => 'POST', 'callback' => array(__CLASS__, 'payment_status'), 'permission_callback' => $manova));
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
        $phone = substr(self::digits(isset($data['phone']) ? $data['phone'] : ''), -10);
        if ($number === '' || strlen($phone) !== 10) return new WP_REST_Response(array('found' => false), 404);

        $order = self::find_order($number);
        if (!$order || !self::phone_matches($order, $phone)) return new WP_REST_Response(array('found' => false), 404);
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
        return str_replace(' src=', ' data-bot="' . esc_attr($key) . '" src=', $tag);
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
