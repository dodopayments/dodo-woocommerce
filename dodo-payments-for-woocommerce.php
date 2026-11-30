<?php

/**
 * Plugin Name: Dodo Payments for WooCommerce
 * Plugin URI: https://dodopayments.com
 * Short Description: Accept payments globally within minutes.
 * Description: Dodo Payments plugin for WooCommerce. Accept payments from your customers using Dodo Payments.
 * Version: 0.6.1
 * Author: Dodo Payments
 * Developer: Dodo Payments
 * Text Domain: dodo-payments-for-woocommerce
 *
 * License:           GPL v3 or later
 * License URI:       https://www.gnu.org/licenses/gpl-3.0.html
 *
 * Requires PHP: 7.4
 * Requires at least: 6.1
 * Requires Plugins: woocommerce
 * WC requires at least: 7.9
 * WC tested up to: 9.6
 */

if (!defined('ABSPATH')) {
    exit; // Exit if accessed directly.
}

if (!in_array('woocommerce/woocommerce.php', apply_filters('active_plugins', get_option('active_plugins')))) {
    return;
}

// NOTE: Order of inclusion is important here. We want to include the DB classes before the API class.
require_once plugin_dir_path(__FILE__) . 'includes/class-dodo-payments-product-db.php';
require_once plugin_dir_path(__FILE__) . 'includes/class-dodo-payments-payment-db.php';
require_once plugin_dir_path(__FILE__) . 'includes/class-dodo-payments-coupon-db.php';
require_once plugin_dir_path(__FILE__) . 'includes/class-dodo-payments-subscription-db.php';

require_once plugin_dir_path(__FILE__) . 'includes/class-dodo-payments-cart-exception.php';
require_once plugin_dir_path(__FILE__) . 'includes/class-dodo-payments-checkout-settings.php';

require_once plugin_dir_path(__FILE__) . 'includes/class-dodo-payments-api.php';
require_once plugin_dir_path(__FILE__) . 'includes/class-dodo-standard-webhook.php';
// Create database tables on plugin activation
register_activation_hook(__FILE__, function () {
    Dodo_Payments_Product_DB::create_table();
    Dodo_Payments_Payment_DB::create_table();
    Dodo_Payments_Coupon_DB::create_table();
    Dodo_Payments_Subscription_DB::create_table();
});

// Make the plugin HPOS compatible
add_action('before_woocommerce_init', function () {
    if (class_exists(\Automattic\WooCommerce\Utilities\FeaturesUtil::class)) {
        \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility('custom_order_tables', __FILE__, true);
    }
});

add_action('plugins_loaded', 'dodo_payments_init');

// WooCommerce only saves a settings section when the posted form carries its own
// `save` button, so a submission from the reset button has to be let through.
add_filter('woocommerce_save_settings_checkout_dodo_payments', function ($save) {
    // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Presence check only; WC_Admin_Settings::save() verifies the nonce.
    return $save || !empty($_POST[Dodo_Payments_Checkout_Settings::RESET_FIELD]);
});

/**
 * Initializes the Dodo Payments payment gateway for WooCommerce.
 *
 * Registers the Dodo Payments gateway class if WooCommerce is active, enabling support for standard payments and subscriptions, including subscription lifecycle management and webhook handling.
 */
function dodo_payments_init()
{
    if (class_exists('WC_Payment_Gateway')) {
        class Dodo_Payments_WC_Gateway extends WC_Payment_Gateway
        {
            public ?string $instructions;

            private bool $testmode;
            private string $api_key;
            private string $webhook_key;

            protected Dodo_Payments_API $dodo_payments_api;

            private string $global_tax_category;
            private bool $global_tax_inclusive;

            /**
             * Checkout Session feature flag overrides selected in the settings page.
             * Only flags explicitly set to Enabled/Disabled are present; flags left
             * at "Default" are omitted so the API keeps control of defaults.
             * @var array<string, bool>
             */
            private array $checkout_feature_flags = array();

            /**
             * Checkout Session request fragment assembled from the settings page.
             * Order-independent; the return and cancel URLs are resolved per order
             * at payment time.
             *
             * @var array<string, mixed>
             */
            private array $checkout_options = array();

            public function __construct()
            {
                $this->id = 'dodo_payments';
                $this->icon = plugins_url('/assets/logo.png', __FILE__);
                $this->has_fields = false;

                $this->method_title = __('Dodo Payments', 'dodo-payments-for-woocommerce');
                $this->method_description = __('Accept payments via Dodo Payments.', 'dodo-payments-for-woocommerce');

                // Declare subscription support.
                //
                // `gateway_scheduled_payments` tells WooCommerce Subscriptions that
                // Dodo Payments schedules and bills renewals itself, so WCS should NOT
                // run its own renewal scheduler against these subscriptions. Without
                // this token WCS would flip every active Dodo subscription to on-hold
                // at its locally-scheduled renewal time and create an orphan renewal
                // order, even though Dodo would have gone on to bill the customer
                // successfully on its own schedule. The plugin satisfies the contract
                // by reacting to inbound `payment.succeeded` webhooks (with a
                // subscription_id) and creating the matching WC renewal order via
                // `handle_payment_webhook` -> `create_renewal_order`.
                $this->supports = array(
                    'products',
                    'subscriptions',
                    'subscription_cancellation',
                    'subscription_suspension',
                    'subscription_reactivation',
                    'gateway_scheduled_payments',
                );

                $this->enabled = $this->get_option('enabled');
                $this->title = $this->get_option('title');
                $this->description = $this->get_option('description');
                $this->instructions = $this->get_option('instructions');

                $this->testmode = 'yes' === $this->get_option('testmode');
                $this->api_key = $this->testmode ? $this->get_option('test_api_key') : $this->get_option('live_api_key');
                $this->webhook_key = $this->testmode ? $this->get_option('test_webhook_key') : $this->get_option('live_webhook_key');

                $this->global_tax_category = $this->get_option('global_tax_category');
                $this->global_tax_inclusive = 'yes' === $this->get_option('global_tax_inclusive');

                // Read after init_form_fields()/init_settings(): WC_Settings_API falls
                // back to a field's declared default only once the form fields are
                // registered, and several of the checkout options default to "yes".
                $this->init_form_fields();
                $this->init_settings();

                $this->checkout_feature_flags = $this->get_checkout_feature_flag_overrides();
                $this->checkout_options = Dodo_Payments_Checkout_Settings::build_request_options(
                    array($this, 'get_option')
                );

                $this->init_dodo_payments_api();

                add_action('woocommerce_update_options_payment_gateways_' . $this->id, array($this, 'process_admin_options'));

                add_action('admin_notices', array($this, 'display_errors'));

                add_action('admin_notices', array($this, 'maybe_warn_missing_webhook_key'));

                add_action('admin_enqueue_scripts', array($this, 'enqueue_admin_assets'));

                add_action('woocommerce_thankyou_' . $this->id, array($this, 'thank_you_page'));

                // webhook to http://<site-host>/wc-api/dodo_payments
                add_action('woocommerce_api_' . $this->id, array($this, 'webhook'));

                // Subscription-related actions
                if (class_exists('WC_Subscriptions')) {
                    add_action('woocommerce_subscription_status_updated', array($this, 'handle_subscription_status_updated'), 10, 3);
                    add_action('woocommerce_subscription_dates_updated', array($this, 'handle_subscription_date_change'), 10, 2);
                }
            }

            public function handle_subscription_status_updated($subscription, $new_status, $old_status)
            {
                if ($subscription->get_payment_method() !== $this->id) {
                    return;
                }

                switch ($new_status) {
                    case 'on-hold':
                        $this->suspend_subscription($subscription);
                        break;
                    case 'pending-cancel':
                        $this->cancel_subscription_at_next_billing_date($subscription);
                        break;
                    case 'cancelled':
                        $this->cancel_subscription($subscription);
                        break;
                    case 'expired':
                        // When a subscription expires, we should also cancel it in Dodo Payments
                        $this->cancel_subscription($subscription);
                        break;
                    case 'active':
                        if ($old_status === 'on-hold') {
                            $this->reactivate_subscription($subscription);
                        }
                        break;
                }
            }

            public function handle_subscription_date_change($subscription, $changed_dates)
            {
                if ($subscription->get_payment_method() !== $this->id) {
                    return;
                }

                $dodo_subscription_id = Dodo_Payments_Subscription_DB::get_dodo_subscription_id($subscription->get_id());
                if (!$dodo_subscription_id) {
                    return;
                }

                $subscription->add_order_note(__('Dodo Payments: Manual subscription date changes are not yet supported and will not be synced.', 'dodo-payments-for-woocommerce'));
            }

            private function init_dodo_payments_api()
            {
                $this->dodo_payments_api = new Dodo_Payments_API(array(
                    'testmode' => $this->testmode,
                    'api_key' => $this->api_key,
                    'global_tax_category' => $this->global_tax_category,
                    'global_tax_inclusive' => $this->global_tax_inclusive,
                    'feature_flags' => $this->checkout_feature_flags,
                    'checkout_options' => $this->checkout_options,
                    'send_customer_phone' => 'yes' === $this->get_option(Dodo_Payments_Checkout_Settings::PREFIX . 'send_phone'),
                    'send_customer_business_name' => 'yes' === $this->get_option(Dodo_Payments_Checkout_Settings::PREFIX . 'send_business_name'),
                ));
            }

            /**
             * Initializes the form fields for Dodo Payments settings page
             *
             * @return void
             *
             * @since 0.1.0
             */
            public function init_form_fields()
            {
                $webhook_url = add_query_arg('wc-api', $this->id, trailingslashit(home_url()));

                $this->form_fields = array(
                    'enabled' => array(
                        'title' => __('Enable/Disable', 'dodo-payments-for-woocommerce'),
                        'type' => 'checkbox',
                        'label' => __('Enable Dodo Payments', 'dodo-payments-for-woocommerce'),
                        'default' => 'no'
                    ),
                    'title' => array(
                        'title' => __('Title', 'dodo-payments-for-woocommerce'),
                        'type' => 'text',
                        'default' => __('Dodo Payments', 'dodo-payments-for-woocommerce'),
                        'desc_tip' => false,
                        'description' => __('Title for our payment method that the user will see on the checkout page.', 'dodo-payments-for-woocommerce'),
                    ),
                    'description' => array(
                        'title' => __('Description', 'dodo-payments-for-woocommerce'),
                        'type' => 'textarea',
                        'default' => __('Pay via Dodo Payments', 'dodo-payments-for-woocommerce'),
                        'desc_tip' => false,
                        'description' => __('Description for our payment method that the user will see on the checkout page.', 'dodo-payments-for-woocommerce'),
                    ),
                    'instructions' => array(
                        'title' => __('Instructions', 'dodo-payments-for-woocommerce'),
                        'type' => 'textarea',
                        'default' => '',
                        'desc_tip' => false,
                        'description' => __('Instructions that will be added to the thank you page and emails.', 'dodo-payments-for-woocommerce'),
                    ),
                    'testmode' => array(
                        'title' => __('Test Mode', 'dodo-payments-for-woocommerce'),
                        'type' => 'checkbox',
                        'label' => __('Enable Test Mode, <b>No actual payments will be made, always remember to disable this when you are ready to go live</b>', 'dodo-payments-for-woocommerce'),
                        'default' => 'no'
                    ),
                    'live_api_key' => array(
                        'title' => __('Live API Key', 'dodo-payments-for-woocommerce'),
                        'type' => 'text',
                        'default' => '',
                        'desc_tip' => false,
                        'description' => __('Your Live API Key. Required to receive payments. Generate one from <b>Dodo Payments (Live Mode) &gt; Developer &gt; API Keys</b>', 'dodo-payments-for-woocommerce'),
                    ),
                    'live_webhook_key' => array(
                        'title' => __('Live Webhook Signing Key', 'dodo-payments-for-woocommerce'),
                        'type' => 'text',
                        'default' => '',
                        'desc_tip' => false,
                        'description' => __('Your Live Webhook Signing Key. Required: without it, payment webhooks are rejected and orders are not marked as paid. Generate one from <b>Dodo Payments (Live Mode) &gt; Developer &gt; Webhooks</b>, use the Webhook Endpoint below as the webhook URL.', 'dodo-payments-for-woocommerce'),
                    ),
                    'test_api_key' => array(
                        'title' => __('Test API Key', 'dodo-payments-for-woocommerce'),
                        'type' => 'text',
                        'default' => '',
                        'desc_tip' => false,
                        'description' => __('Your Test API Key. Optional, only required if you want to receive test payments. Generate one from <b>Dodo Payments (Test Mode) &gt; Developer &gt; API Keys</b>', 'dodo-payments-for-woocommerce'),
                    ),
                    'test_webhook_key' => array(
                        'title' => __('Test Webhook Signing Key', 'dodo-payments-for-woocommerce'),
                        'type' => 'text',
                        'default' => '',
                        'desc_tip' => false,
                        'description' => __('Your Test Webhook Signing Key. Optional, only required if you want to receive test payments. Generate one from <b>Dodo Payments (Test Mode) &gt; Developer &gt; Webhooks</b>, use the Webhook Endpoint below as the webhook URL.', 'dodo-payments-for-woocommerce'),
                    ),
                    // A row in the keys table rather than a section heading: a
                    // heading would close the table, and the tax settings after it
                    // would then read as part of a webhook section.
                    'webhook_endpoint' => array(
                        'title' => __('Webhook Endpoint', 'dodo-payments-for-woocommerce'),
                        'type' => 'dodo_webhook_url',
                        'url' => $webhook_url,
                        'description' => __('Webhook endpoint for Dodo Payments. Use this URL when generating a webhook signing key on Dodo Payments Dashboard.', 'dodo-payments-for-woocommerce'),
                    ),
                    'global_tax_category' => array(
                        'title' => __('Global Tax Category', 'dodo-payments-for-woocommerce'),
                        'type' => 'select',
                        'options' => array(
                            'digital_products' => __('Digital Products', 'dodo-payments-for-woocommerce'),
                            'saas' => __('SaaS', 'dodo-payments-for-woocommerce'),
                            'e_book' => __('E-Book', 'dodo-payments-for-woocommerce'),
                            'edtech' => __('EdTech', 'dodo-payments-for-woocommerce'),
                        ),
                        'default' => 'digital_products',
                        'desc_tip' => false,
                        'description' => __('Select the tax category for all products. You can override this on a per-product basis on Dodo Payments Dashboard.', 'dodo-payments-for-woocommerce'),
                    ),
                    'global_tax_inclusive' => array(
                        'title' => __('All Prices are Tax Inclusive', 'dodo-payments-for-woocommerce'),
                        'type' => 'checkbox',
                        'default' => 'no',
                        'desc_tip' => false,
                        'description' => __('Select if tax is included on all product prices. You can override this on a per-product basis on Dodo Payments Dashboard.', 'dodo-payments-for-woocommerce'),
                    ),
                );

                // Checkout Session options, in front of the feature flags so the
                // page reads outermost-first: where customers go, how the page
                // looks, then the finer behavioural switches.
                $this->form_fields = array_merge(
                    $this->form_fields,
                    Dodo_Payments_Checkout_Settings::form_fields()
                );

                // Collapsible, like the sections above it. Before 0.6.0 nothing on
                // this page folded; this section is long enough that leaving it
                // as the one flat block on the screen would be the odd one out.
                $this->form_fields['checkout_feature_flags_section'] = array(
                    'title' => __('Checkout Feature Flags', 'dodo-payments-for-woocommerce'),
                    'type' => 'title',
                    'class' => Dodo_Payments_Checkout_Settings::SECTION_CLASS,
                    'description' => __('Control the behavior of the hosted Dodo Payments checkout page. Flags set to "Default" are not sent with the checkout session, so the Dodo Payments API applies its default.', 'dodo-payments-for-woocommerce'),
                );

                foreach (self::checkout_feature_flag_definitions() as $flag_key => $flag) {
                    $description = $flag['description'];
                    if (isset($flag['api_default'])) {
                        $description .= ' ' . sprintf(
                            /* translators: %s: "Enabled" or "Disabled" */
                            __('Default: %s.', 'dodo-payments-for-woocommerce'),
                            'yes' === $flag['api_default']
                                ? __('Enabled', 'dodo-payments-for-woocommerce')
                                : __('Disabled', 'dodo-payments-for-woocommerce')
                        );
                    }

                    $this->form_fields['feature_flag_' . $flag_key] = array(
                        'title' => $flag['title'],
                        'type' => 'select',
                        'options' => array(
                            '' => __('Default', 'dodo-payments-for-woocommerce'),
                            'yes' => __('Enabled', 'dodo-payments-for-woocommerce'),
                            'no' => __('Disabled', 'dodo-payments-for-woocommerce'),
                        ),
                        'default' => '',
                        'desc_tip' => false,
                        'description' => $description,
                    );
                }
            }

            /**
             * The Checkout Session `feature_flags` fields the settings page exposes,
             * keyed by the exact API field name.
             *
             * See https://docs.dodopayments.com/api-reference/checkout-sessions/create#body-feature-flags
             *
             * `api_default` mirrors the API's default for the flag and is only used
             * for the field's hint text. The customer-editing flags (other than
             * business_name) don't state a default in the API reference, but the
             * backend defaults them to false.
             *
             * @return array<string, array{title: string, description: string, api_default: string}>
             *
             * @since 0.5.0
             */
            private static function checkout_feature_flag_definitions()
            {
                $definitions = array(
                    'allow_currency_selection' => array(
                        'title' => __('Allow Currency Selection', 'dodo-payments-for-woocommerce'),
                        'description' => __('Let customers change the currency they pay in on the hosted checkout.', 'dodo-payments-for-woocommerce'),
                        'api_default' => 'yes',
                    ),
                    'allow_discount_code' => array(
                        'title' => __('Allow Discount Codes', 'dodo-payments-for-woocommerce'),
                        'description' => __('Let customers apply a Dodo Payments discount code on the hosted checkout. Note: a WooCommerce coupon applied to the order is already passed along automatically.', 'dodo-payments-for-woocommerce'),
                        'api_default' => 'yes',
                    ),
                    'allow_tax_id' => array(
                        'title' => __('Allow Tax ID', 'dodo-payments-for-woocommerce'),
                        'description' => __('Let customers add a tax ID on the hosted checkout.', 'dodo-payments-for-woocommerce'),
                        'api_default' => 'yes',
                    ),
                    'allow_phone_number_collection' => array(
                        'title' => __('Collect Phone Number', 'dodo-payments-for-woocommerce'),
                        'description' => __('Collect the customer\'s phone number on the hosted checkout.', 'dodo-payments-for-woocommerce'),
                        'api_default' => 'yes',
                    ),
                    'require_phone_number' => array(
                        'title' => __('Require Phone Number', 'dodo-payments-for-woocommerce'),
                        'description' => __('Require customers to provide a phone number to complete checkout.', 'dodo-payments-for-woocommerce'),
                        'api_default' => 'no',
                    ),
                    'allow_editing_addons' => array(
                        'title' => __('Allow Editing Addons', 'dodo-payments-for-woocommerce'),
                        'description' => __('Let customers add or remove addons on a subscription product during checkout.', 'dodo-payments-for-woocommerce'),
                        'api_default' => 'no',
                    ),
                    'always_create_new_customer' => array(
                        'title' => __('Always Create New Customer', 'dodo-payments-for-woocommerce'),
                        'description' => __('Always create a new Dodo Payments customer for the checkout instead of reusing an existing customer with the same email.', 'dodo-payments-for-woocommerce'),
                        'api_default' => 'no',
                    ),
                    'redirect_immediately' => array(
                        'title' => __('Redirect Immediately', 'dodo-payments-for-woocommerce'),
                        'description' => __('Redirect customers back to your store immediately after payment completion.', 'dodo-payments-for-woocommerce'),
                        'api_default' => 'no',
                    ),
                );

                $customer_editable_fields = array(
                    'email' => __('Email', 'dodo-payments-for-woocommerce'),
                    'name' => __('Name', 'dodo-payments-for-woocommerce'),
                    'business_name' => __('Business Name', 'dodo-payments-for-woocommerce'),
                    'tax_id' => __('Tax ID', 'dodo-payments-for-woocommerce'),
                    'country' => __('Country', 'dodo-payments-for-woocommerce'),
                    'state' => __('State', 'dodo-payments-for-woocommerce'),
                    'city' => __('City', 'dodo-payments-for-woocommerce'),
                    'street' => __('Street', 'dodo-payments-for-woocommerce'),
                    'zipcode' => __('Zipcode', 'dodo-payments-for-woocommerce'),
                );

                foreach ($customer_editable_fields as $field_key => $field_label) {
                    $definitions['allow_customer_editing_' . $field_key] = array(
                        /* translators: %s: name of the checkout field the customer may edit, e.g. "Email" */
                        'title' => sprintf(__('Customer Can Edit %s', 'dodo-payments-for-woocommerce'), $field_label),
                        /* translators: %s: name of the checkout field the customer may edit, e.g. "Email" */
                        'description' => sprintf(__('Let customers edit the %s field on the hosted checkout. Changes made there are not synced back to the WooCommerce order.', 'dodo-payments-for-woocommerce'), $field_label),
                        'api_default' => 'no',
                    );
                }

                return $definitions;
            }

            /**
             * Collects the feature flag overrides explicitly set on the settings page.
             *
             * Flags left at "Default" (empty value) are omitted so the Checkout
             * Sessions API applies its own defaults for them.
             *
             * @return array<string, bool>
             *
             * @since 0.5.0
             */
            private function get_checkout_feature_flag_overrides()
            {
                $flags = array();

                foreach (array_keys(self::checkout_feature_flag_definitions()) as $flag_key) {
                    $value = $this->get_option('feature_flag_' . $flag_key, '');
                    if ('yes' === $value) {
                        $flags[$flag_key] = true;
                    } elseif ('no' === $value) {
                        $flags[$flag_key] = false;
                    }
                }

                return $flags;
            }

            /**
             * Saves the settings form, or resets the checkout settings when the
             * reset button submitted it.
             *
             * A reset clears the Checkout Session options and feature flags only;
             * the general settings, API keys and tax options are kept. Unsaved
             * edits elsewhere on the page are discarded rather than half-applied.
             * WooCommerce has already verified the settings nonce and the
             * manage_woocommerce capability before this runs.
             *
             * @return bool Whether anything was saved.
             *
             * @since 0.6.0
             */
            public function process_admin_options()
            {
                // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified by WC_Admin_Settings::save().
                if (empty($_POST[Dodo_Payments_Checkout_Settings::RESET_FIELD])) {
                    return parent::process_admin_options();
                }

                $this->init_settings();
                $this->settings = Dodo_Payments_Checkout_Settings::reset_settings(
                    $this->settings,
                    array(Dodo_Payments_Checkout_Settings::PREFIX, 'feature_flag_')
                );

                return update_option(
                    $this->get_option_key(),
                    apply_filters('woocommerce_settings_api_sanitized_fields_' . $this->id, $this->settings),
                    'yes'
                );
            }

            /**
             * Renders the webhook endpoint as a row beside the signing keys.
             *
             * Dispatched by WC_Settings_API for form fields of type `dodo_webhook_url`.
             * The URL is shown as wrapping text rather than in an input, which
             * would clip a long site address. The copy button ships hidden and is
             * revealed by the admin script once it is wired up, so it never shows
             * as a button that does nothing.
             *
             * @param string $key  Form field key.
             * @param array<string, mixed> $data Form field definition.
             * @return string
             *
             * @since 0.6.0
             */
            public function generate_dodo_webhook_url_html($key, $data)
            {
                $field_key = $this->get_field_key($key);
                $data = wp_parse_args($data, array('title' => '', 'description' => '', 'url' => ''));

                ob_start();
                ?>
                <tr valign="top">
                    <th scope="row" class="titledesc">
                        <?php echo esc_html($data['title']); ?>
                    </th>
                    <td class="forminp">
                        <div class="dodo-webhook-url">
                            <code class="dodo-webhook-url__value" id="<?php echo esc_attr($field_key); ?>"><?php echo esc_html($data['url']); ?></code>
                            <button type="button" class="button dodo-copy" data-copy-target="<?php echo esc_attr($field_key); ?>" hidden>
                                <?php esc_html_e('Copy', 'dodo-payments-for-woocommerce'); ?>
                            </button>
                            <span class="dodo-copy__status" role="status" aria-live="polite"></span>
                        </div>
                        <p class="description"><?php echo wp_kses_post($data['description']); ?></p>
                    </td>
                </tr>
                <?php
                return ob_get_clean();
            }

            /**
             * Renders the repeatable extra-questions table.
             *
             * Dispatched by WC_Settings_API for form fields of type `dodo_custom_fields`.
             *
             * @param string $key  Form field key.
             * @param array<string, mixed> $data Form field definition.
             * @return string
             *
             * @since 0.6.0
             */
            public function generate_dodo_custom_fields_html($key, $data)
            {
                return Dodo_Payments_Checkout_Settings::render_custom_fields(
                    $this->get_field_key($key),
                    wp_parse_args($data, array('title' => '', 'description' => '')),
                    $this->get_option($key)
                );
            }

            /**
             * Loads the repeater, the reset button and the collapsible sections.
             *
             * Restricted to this gateway's own settings screen: the settings page
             * is the only place any of this markup exists, and WooCommerce admin
             * screens are shared with every other gateway.
             *
             * @return void
             *
             * @since 0.6.0
             */
            /**
             * Warns store managers when the gateway is enabled without a webhook
             * signing key for the current mode. Webhooks are rejected without one,
             * so orders would never be marked as paid.
             *
             * @return void
             */
            public function maybe_warn_missing_webhook_key()
            {
                if ('yes' !== $this->enabled || '' !== trim((string) $this->webhook_key)) {
                    return;
                }
                if (!current_user_can('manage_woocommerce')) {
                    return;
                }

                $settings_url = admin_url('admin.php?page=wc-settings&tab=checkout&section=' . $this->id);
                $message = $this->testmode
                    ? __('Dodo Payments: no Test Webhook Signing Key is set, so payment webhooks are rejected and test orders will not be marked as paid.', 'dodo-payments-for-woocommerce')
                    : __('Dodo Payments: no Live Webhook Signing Key is set, so payment webhooks are rejected and orders will not be marked as paid.', 'dodo-payments-for-woocommerce');

                printf(
                    '<div class="notice notice-warning"><p>%s <a href="%s">%s</a></p></div>',
                    esc_html($message),
                    esc_url($settings_url),
                    esc_html__('Add the signing key', 'dodo-payments-for-woocommerce')
                );
            }

            public function enqueue_admin_assets()
            {
                if (!$this->is_gateway_settings_screen()) {
                    return;
                }

                $version = self::plugin_version();

                wp_enqueue_style(
                    'dodo-payments-admin-settings',
                    plugins_url('/assets/admin-settings.css', __FILE__),
                    array(),
                    $version
                );

                if (wp_script_is('wc-enhanced-select', 'registered')) {
                    wp_enqueue_script('wc-enhanced-select');
                }

                wp_enqueue_script(
                    'dodo-payments-admin-settings',
                    plugins_url('/assets/admin-settings.js', __FILE__),
                    array('jquery'),
                    $version,
                    true
                );

                wp_localize_script(
                    'dodo-payments-admin-settings',
                    'dodoPaymentsSettings',
                    array(
                        'sectionClass' => Dodo_Payments_Checkout_Settings::SECTION_CLASS,
                        'cancelModeField' => $this->get_field_key(Dodo_Payments_Checkout_Settings::PREFIX . 'cancel_url_mode'),
                        'cancelCustomField' => $this->get_field_key(Dodo_Payments_Checkout_Settings::PREFIX . 'cancel_url_custom'),
                        'resetField' => Dodo_Payments_Checkout_Settings::RESET_FIELD,
                        'i18n' => array(
                            'reset' => __('Reset to defaults', 'dodo-payments-for-woocommerce'),
                            'copied' => __('Copied', 'dodo-payments-for-woocommerce'),
                            'copyFailed' => __('Press Ctrl+C (⌘C on Mac) to copy', 'dodo-payments-for-woocommerce'),
                            'resetConfirm' => __('Reset every checkout option and feature flag to its default? Your general settings, API keys and webhook signing keys are kept. Unsaved changes on this page will be lost.', 'dodo-payments-for-woocommerce'),
                            'oneField' => __('1 setting', 'dodo-payments-for-woocommerce'),
                            /* translators: %d: number of settings in the section */
                            'manyFields' => __('%d settings', 'dodo-payments-for-woocommerce'),
                        ),
                    )
                );
            }

            /**
             * Whether the current admin request is this gateway's settings screen.
             *
             * @return bool
             *
             * @since 0.6.0
             */
            private function is_gateway_settings_screen()
            {
                if (!function_exists('get_current_screen')) {
                    return false;
                }

                $screen = get_current_screen();

                if (!$screen || 'woocommerce_page_wc-settings' !== $screen->id) {
                    return false;
                }

                // Read-only screen detection for asset loading; no state is changed
                // here, so a nonce check would be meaningless.
                // phpcs:disable WordPress.Security.NonceVerification.Recommended
                $tab = isset($_GET['tab']) ? sanitize_text_field(wp_unslash($_GET['tab'])) : '';
                $section = isset($_GET['section']) ? sanitize_text_field(wp_unslash($_GET['section'])) : '';
                // phpcs:enable WordPress.Security.NonceVerification.Recommended

                return 'checkout' === $tab && $this->id === $section;
            }

            /**
             * The plugin version, used to bust cached admin assets.
             *
             * Falls back to the file's modification time rather than a literal, so
             * there is no second copy of the version to drift out of step with the
             * plugin header.
             *
             * @return string
             *
             * @since 0.6.0
             */
            private static function plugin_version()
            {
                if (!function_exists('get_plugin_data')) {
                    require_once ABSPATH . 'wp-admin/includes/plugin.php';
                }

                $data = get_plugin_data(__FILE__, false, false);

                if (!empty($data['Version'])) {
                    return $data['Version'];
                }

                $modified = filemtime(__FILE__);

                return $modified ? (string) $modified : '';
            }

            /**
             * Resolves the URL the customer is sent to after paying.
             *
             * The configured return URL falls back to exactly what the gateway
             * sent before the setting existed, so an unconfigured store is
             * unaffected.
             *
             * @param WC_Order $order
             * @return string
             *
             * @since 0.6.0
             */
            private function get_checkout_return_url($order)
            {
                $return_url = Dodo_Payments_Checkout_Settings::resolve_return_url(
                    $this->get_option(Dodo_Payments_Checkout_Settings::PREFIX . 'return_url'),
                    $this->get_return_url($order),
                    $order
                );

                /**
                 * Filters the URL the customer is redirected to after a successful checkout.
                 *
                 * @param string $return_url The resolved return URL.
                 * @param WC_Order $order The WooCommerce order the checkout is for.
                 *
                 * @since 0.6.0
                 */
                return apply_filters('dodo_payments_checkout_return_url', $return_url, $order);
            }

            public function process_payment($order_id)
            {
                $order = wc_get_order($order_id);
                $order->update_status('pending-payment', __('Awaiting payment via Dodo Payments', 'dodo-payments-for-woocommerce'));
                wc_reduce_stock_levels($order_id);

                if ($order->get_total() == 0) {
                    $order->payment_complete();

                    WC()->cart->empty_cart();
                    return array(
                        'result' => 'success',
                        'redirect' => $this->get_checkout_return_url($order)
                    );
                }

                $res = $this->do_payment($order);
                WC()->cart->empty_cart();
                return $res;
            }

            public function thank_you_page()
            {
                if ($this->instructions) {
                    echo wp_kses_post(wpautop(wptexturize($this->instructions)));
                }
            }

            public function do_payment($order)
            {
                // Check if order contains subscription products
                $contains_subscription = $this->order_contains_subscription($order);

                try {
                    $synced_products = $this->sync_products($order);

                    /** @var string[] */
                    $coupons = $order->get_coupon_codes();
                    $dodo_discount_code = null;

                    if (count($coupons) > 1) {
                        $message = __('Dodo Payments: Multiple Coupon codes are not supported.', 'dodo-payments-for-woocommerce');
                        $order->add_order_note($message);
                        wc_add_notice($message, 'error');

                        return array('result' => 'failure');
                    }

                    if (count($coupons) == 1) {
                        $coupon_code = $coupons[0];

                        try {
                            $dodo_discount_code = $this->sync_coupon($coupon_code);
                        } catch (Dodo_Payments_Cart_Exception $e) {
                            wc_add_notice($e->getMessage(), 'error');

                            return array('result' => 'failure');
                        } catch (Exception $e) {
                            $order->add_order_note(
                                sprintf(
                                    // translators: %1$s: Error message
                                    __('Dodo Payments Error: %1$s', 'dodo-payments-for-woocommerce'),
                                    $e->getMessage()
                                )
                            );
                            wc_add_notice(__('Dodo Payments: an unexpected error occured.', 'dodo-payments-for-woocommerce'), 'error');

                            return array('result' => 'failure');
                        }
                    }

                    // Pass the WooCommerce order id (and subscription id, if any) via
                    // metadata so the webhook handlers can resolve the WC entities even
                    // before any payment_id/subscription_id mapping is recorded locally.
                    // The deprecated /payments and /subscriptions endpoints returned
                    // those IDs synchronously, but POST /checkouts only returns a
                    // checkout session id + url -- the resource IDs arrive via webhooks.
                    $metadata = array(
                        'wc_order_id' => (string) $order->get_id(),
                    );

                    if ($contains_subscription && function_exists('wcs_get_subscriptions_for_order')) {
                        $wc_subscriptions = wcs_get_subscriptions_for_order($order->get_id());
                        if (!empty($wc_subscriptions)) {
                            $wc_subscription = reset($wc_subscriptions);
                            $metadata['wc_subscription_id'] = (string) $wc_subscription->get_id();
                        }
                    }

                    $cancel_url = Dodo_Payments_Checkout_Settings::resolve_cancel_url(
                        $this->get_option(Dodo_Payments_Checkout_Settings::PREFIX . 'cancel_url_mode'),
                        $this->get_option(Dodo_Payments_Checkout_Settings::PREFIX . 'cancel_url_custom'),
                        $order
                    );

                    $response = $this->dodo_payments_api->create_checkout_session(
                        $order,
                        $synced_products,
                        $dodo_discount_code,
                        $this->get_checkout_return_url($order),
                        $metadata,
                        null,
                        $cancel_url
                    );
                } catch (Exception $e) {
                    $order->add_order_note(
                        sprintf(
                            // translators: %1$s: Error message
                            __('Dodo Payments Error: %1$s', 'dodo-payments-for-woocommerce'),
                            $e->getMessage()
                        )
                    );

                    return array('result' => 'failure');
                }

                if (empty($response['checkout_url'])) {
                    $order->add_order_note(
                        __('Failed to create checkout session in Dodo Payments: Invalid response', 'dodo-payments-for-woocommerce')
                    );
                    return array('result' => 'failure');
                }

                $order->add_order_note(
                    sprintf(
                        // translators: %1$s: Checkout session ID
                        __('Checkout session created in Dodo Payments: %1$s', 'dodo-payments-for-woocommerce'),
                        isset($response['session_id']) ? $response['session_id'] : ''
                    )
                );

                return array(
                    'result' => 'success',
                    'redirect' => $response['checkout_url'],
                );
            }

            /**
             * Syncs products from WooCommerce to Dodo Payments
             *
             * @param \WC_Order $order
             * @return array{amount: mixed, product_id: string, quantity: mixed}[]
             *
             * @since 0.1.0
             */
            private function sync_products($order)
            {
                $items = $order->get_items();
                $mapped_products = array();

                foreach ($items as $item) {
                    $product = $item->get_product();
                    $local_product_id = $product->get_id();

                    // Check if this is a subscription product
                    $is_subscription = false;
                    if (class_exists('WC_Subscriptions_Product') && WC_Subscriptions_Product::is_subscription($product)) {
                        $is_subscription = true;
                    }

                    // Check if product is already mapped
                    $dodo_product_id = Dodo_Payments_Product_DB::get_dodo_product_id($local_product_id);
                    $dodo_product = null;

                    if ($dodo_product_id) {
                        $dodo_product = $this->dodo_payments_api->get_product($dodo_product_id);

                        if (!!$dodo_product) {
                            try {
                                if ($is_subscription) {
                                    $this->dodo_payments_api->update_subscription_product($dodo_product['product_id'], $product);
                                } else {
                                    $this->dodo_payments_api->update_product($dodo_product['product_id'], $product);
                                }
                            } catch (Exception $e) {
                                $order->add_order_note(
                                    sprintf(
                                        // translators: %1$s: Error message
                                        __('Failed to update product in Dodo Payments: %1$s', 'dodo-payments-for-woocommerce'),
                                        $e->getMessage(),
                                    )
                                );

                                continue;
                            }
                        }
                    }

                    if (!$dodo_product_id || !$dodo_product) {
                        try {
                            if ($is_subscription) {
                                $response_body = $this->dodo_payments_api->create_subscription_product($product);
                            } else {
                                $response_body = $this->dodo_payments_api->create_product($product);
                            }
                        } catch (Exception $e) {
                            $order->add_order_note(
                                sprintf(
                                    // translators: %1$s: Error message
                                    __('Dodo Payments Error: %1$s', 'dodo-payments-for-woocommerce'),
                                    $e->getMessage(),
                                )
                            );

                            continue;
                        }

                        $dodo_product_id = $response_body['product_id'];
                        // Save the mapping
                        Dodo_Payments_Product_DB::save_mapping($local_product_id, $dodo_product_id);

                        // sync image to dodo payments
                        try {
                            $this->dodo_payments_api->sync_image_for_product($product, $dodo_product_id);
                        } catch (Exception $e) {
                            $order->add_order_note(
                                sprintf(
                                    // translators: %1$s: Error message
                                    __('Failed to sync image for product in Dodo Payments: %1$s', 'dodo-payments-for-woocommerce'),
                                    $e->getMessage(),
                                )
                            );
                        }
                    }

                    $mapped_products[] = array(
                        'product_id' => $dodo_product_id,
                        'quantity' => $item->get_quantity(),
                        'amount' => Dodo_Payments_API::to_minor_units($product->get_price())
                    );
                }

                return $mapped_products;
            }

            /**
             * Syncs a coupon from WooCommerce to Dodo Payments
             *
             * @param string $coupon_code
             * @return string Dodo Payments discount code
             * @throws Dodo_Payments_Cart_Exception If the coupon is not a percentage discount code
             * @throws Exception If the coupon could not be synced
             *
             * @since 0.2.0
             */
            private function sync_coupon($coupon_code)
            {
                $coupon = new WC_Coupon($coupon_code);
                $coupon_type = $coupon->get_discount_type();

                // TODO: support more discount types later on
                if ($coupon_type !== 'percent') {
                    throw new Dodo_Payments_Cart_Exception('Dodo Payments: Only percentage discount codes are supported.');
                }

                $dodo_discount_id = Dodo_Payments_Coupon_DB::get_dodo_coupon_id($coupon->get_id());
                $dodo_discount = null;

                $dodo_discount_code = null;

                $dodo_discount_req_body = self::wc_coupon_to_dodo_discount_body($coupon);

                if ($dodo_discount_id) {
                    $dodo_discount = $this->dodo_payments_api->get_discount_code($dodo_discount_id);

                    if (!!$dodo_discount) {
                        $dodo_discount = $this->dodo_payments_api->update_discount_code($dodo_discount_id, $dodo_discount_req_body);
                        $dodo_discount_code = $dodo_discount['code'];
                    }
                }

                if (!$dodo_discount_id || !$dodo_discount) {
                    // FIXME: This will not work if the discount code already exists with a different id
                    // need to find a way to get the id of the existing discount code
                    $dodo_discount = $this->dodo_payments_api->create_discount_code($dodo_discount_req_body);

                    $dodo_discount_id = $dodo_discount['discount_id'];
                    $dodo_discount_code = $dodo_discount['code'];

                    // Save the mapping
                    Dodo_Payments_Coupon_DB::save_mapping($coupon->get_id(), $dodo_discount_id);
                }

                return $dodo_discount_code;
            }

            private static function wc_coupon_to_dodo_discount_body($coupon)
            {
                $coupon_amount = (int) $coupon->get_amount() * 100;
                /** @var int|null */
                $usage_limit = $coupon->get_usage_limit() > 0 ? (int) $coupon->get_usage_limit() : null;

                /** @var string[] */
                $product_ids = $coupon->get_product_ids();

                $dodo_product_ids = array();
                foreach ($product_ids as $product_id) {
                    $dodo_product_id = Dodo_Payments_Product_DB::get_dodo_product_id($product_id);

                    if ($dodo_product_id) {
                        array_push($dodo_product_ids, $dodo_product_id);
                    }
                }

                /** @var string[]|null */
                $restricted_to = count($dodo_product_ids) > 0 ? $dodo_product_ids : null;
                /** @var string|null */
                $expires_at = $coupon->get_date_expires() ? (string) $coupon->get_date_expires() : null;

                return array(
                    'type' => 'percentage',
                    'name' => $coupon->get_code(),
                    'code' => $coupon->get_code(),
                    'amount' => $coupon_amount,
                    'expires_at' => $expires_at,
                    'usage_limit' => $usage_limit,
                    'restricted_to' => $restricted_to,
                );
            }

            private function get_base_url()
            {
                return $this->testmode ? 'https://test.dodopayments.com' : 'https://live.dodopayments.com';
            }

            /**
             * Cancels a subscription when cancelled in WooCommerce
             *
             * @param WC_Subscription $subscription
             * @return void
             * @since 0.3.0
             */
            public function cancel_subscription($subscription)
            {
                $dodo_subscription_id = Dodo_Payments_Subscription_DB::get_dodo_subscription_id($subscription->get_id());

                if (!$dodo_subscription_id) {
                    $subscription->add_order_note(__('No Dodo Payments subscription ID found for cancellation.', 'dodo-payments-for-woocommerce'));
                    return;
                }

                try {
                    $this->dodo_payments_api->cancel_subscription($dodo_subscription_id);
                    $subscription->add_order_note(
                        sprintf(
                            // translators: %1$s: Subscription ID
                            __('Subscription cancelled in Dodo Payments: %1$s', 'dodo-payments-for-woocommerce'),
                            $dodo_subscription_id
                        )
                    );
                } catch (Exception $e) {
                    $subscription->add_order_note(
                        sprintf(
                            // translators: %1$s: Error message
                            __('Failed to cancel subscription in Dodo Payments: %1$s', 'dodo-payments-for-woocommerce'),
                            $e->getMessage()
                        )
                    );
                }
            }

            /**
             * Cancels a subscription at next billing date in WooCommerce
             *
             * @param WC_Subscription $subscription
             * @return void
             * @since 0.3.0
             */
            public function cancel_subscription_at_next_billing_date($subscription)
            {
                $dodo_subscription_id = Dodo_Payments_Subscription_DB::get_dodo_subscription_id($subscription->get_id());

                if (!$dodo_subscription_id) {
                    $subscription->add_order_note(__('No Dodo Payments subscription ID found for cancellation.', 'dodo-payments-for-woocommerce'));
                    return;
                }

                try {
                    $this->dodo_payments_api->cancel_subscription_at_next_billing_date($dodo_subscription_id);
                    $subscription->add_order_note(
                        sprintf(
                            // translators: %1$s: Subscription ID
                            __('Subscription scheduled for cancellation at next billing date in Dodo Payments: %1$s', 'dodo-payments-for-woocommerce'),
                            $dodo_subscription_id
                        )
                    );
                } catch (Exception $e) {
                    $subscription->add_order_note(
                        sprintf(
                            // translators: %1$s: Error message
                            __('Failed to cancel subscription in Dodo Payments: %1$s', 'dodo-payments-for-woocommerce'),
                            $e->getMessage()
                        )
                    );
                }
            }

            /**
             * Suspends a subscription in Dodo Payments
             *
             * @param WC_Subscription $subscription
             * @return void
             * @since 0.3.0
             */
            public function suspend_subscription($subscription)
            {
                $dodo_subscription_id = Dodo_Payments_Subscription_DB::get_dodo_subscription_id($subscription->get_id());

                if (!$dodo_subscription_id) {
                    $subscription->add_order_note(__('No Dodo Payments subscription ID found for suspension.', 'dodo-payments-for-woocommerce'));
                    return;
                }

                try {
                    $this->dodo_payments_api->pause_subscription($dodo_subscription_id);
                    $subscription->add_order_note(
                        sprintf(
                            // translators: %1$s: Subscription ID
                            __('Subscription paused in Dodo Payments: %1$s', 'dodo-payments-for-woocommerce'),
                            $dodo_subscription_id
                        )
                    );
                } catch (Exception $e) {
                    $subscription->add_order_note(
                        sprintf(
                            // translators: %1$s: Error message
                            __('Failed to pause subscription in Dodo Payments: %1$s', 'dodo-payments-for-woocommerce'),
                            $e->getMessage()
                        )
                    );
                }
            }

            /**
             * Reactivates a subscription when activated in WooCommerce
             *
             * @param WC_Subscription $subscription
             * @return void
             * @since 0.3.0
             */
            public function reactivate_subscription($subscription)
            {
                $dodo_subscription_id = Dodo_Payments_Subscription_DB::get_dodo_subscription_id($subscription->get_id());

                if (!$dodo_subscription_id) {
                    $subscription->add_order_note(__('No Dodo Payments subscription ID found for reactivation.', 'dodo-payments-for-woocommerce'));
                    return;
                }

                try {
                    $this->dodo_payments_api->resume_subscription($dodo_subscription_id);
                    $subscription->add_order_note(
                        sprintf(
                            // translators: %1$s: Subscription ID
                            __('Subscription resumed in Dodo Payments: %1$s', 'dodo-payments-for-woocommerce'),
                            $dodo_subscription_id
                        )
                    );
                } catch (Exception $e) {
                    $subscription->add_order_note(
                        sprintf(
                            // translators: %1$s: Error message
                            __('Failed to resume subscription in Dodo Payments: %1$s', 'dodo-payments-for-woocommerce'),
                            $e->getMessage()
                        )
                    );
                }
            }

            /**
             * Utility method to check if an order contains subscription products
             *
             * @param WC_Order $order
             * @return bool
             * @since 0.3.0
             */
            private function order_contains_subscription($order)
            {
                if (function_exists('wcs_order_contains_subscription')) {
                    return wcs_order_contains_subscription($order);
                }

                // Fallback check for subscription products
                if (class_exists('WC_Subscriptions_Product')) {
                    foreach ($order->get_items() as $item) {
                        $product = $item->get_product();
                        if ($product && WC_Subscriptions_Product::is_subscription($product)) {
                            return true;
                        }
                    }
                }

                return false;
            }

            public function webhook()
            {
                $headers = [
                    'webhook-signature' => isset($_SERVER['HTTP_WEBHOOK_SIGNATURE']) ? sanitize_text_field($_SERVER['HTTP_WEBHOOK_SIGNATURE']) : '',
                    'webhook-id' => isset($_SERVER['HTTP_WEBHOOK_ID']) ? sanitize_text_field($_SERVER['HTTP_WEBHOOK_ID']) : '',
                    'webhook-timestamp' => isset($_SERVER['HTTP_WEBHOOK_TIMESTAMP']) ? sanitize_text_field($_SERVER['HTTP_WEBHOOK_TIMESTAMP']) : '',
                ];

                // The raw body is required: the signature is computed over the exact
                // bytes Dodo Payments sent, so any sanitization before verification
                // corrupts legitimate payloads (e.g. `%xx`, `<`, repeated whitespace)
                // and makes them fail verification. The verified signature is what
                // validates this input.
                $body = file_get_contents('php://input');

                // Signature failures are always rejected with a non-2xx status so that
                // Dodo Payments does not treat the delivery as successful and retries it.
                try {
                    $webhook = new Dodo_Payments_Standard_Webhook($this->webhook_key);
                } catch (\Exception $e) {
                    error_log('Dodo Payments: Invalid webhook key: ' . $e->getMessage());
                    status_header(401);
                    return;
                }

                try {
                    $payload = $webhook->verify($body, $headers);
                } catch (Exception $e) {
                    error_log('Dodo Payments: Could not verify webhook event: ' . $e->getMessage());
                    status_header(401);
                    return;
                }

                // Can be
                $type = $payload['type'];
                $type_parts = explode('.', $type, 2);

                if (count($type_parts) !== 2) {
                    error_log('Dodo Payments: Invalid webhook event type format: ' . $type);
                    if ($this->testmode) {
                        status_header(400);
                    } else {
                        $this->consume_webhook_silently();
                    }
                    return;
                }

                $kind = $type_parts[0];
                $status = $type_parts[1];

                switch ($kind) {
                    case 'payment':
                        $this->handle_payment_webhook($payload, $status);
                        break;
                    case 'refund':
                        $this->handle_refund_webhook($payload, $status);
                        break;
                    case 'subscription':
                        $this->handle_subscription_webhook($payload, $status);
                        break;
                    default:
                        // Handle other webhook types if needed
                        break;
                }

                $this->consume_webhook_silently();
            }

            /**
             * Handle payment webhook events
             *
             * @param array $payload
             * @param string $status
             * @return void
             */
            private function handle_payment_webhook($payload, $status)
            {
                $payment_id = $payload['data']['payment_id'];
                $order_id = Dodo_Payments_Payment_DB::get_order_id($payment_id);

                // Fallback for checkout-sessions flow: payment_id is unknown at
                // order-placement time, so the mapping is created lazily from the
                // metadata we attached on the checkout session.
                if (!$order_id) {
                    $order_id = $this->resolve_order_id_from_metadata($payload);

                    if ($order_id) {
                        Dodo_Payments_Payment_DB::save_mapping($order_id, $payment_id);
                    }
                }

                if (!$order_id) {
                    error_log('Dodo Payments: Could not find order_id for payment: ' . $payment_id);
                    return;
                }

                $order = wc_get_order($order_id);

                if (!$order) {
                    error_log('Dodo Payments: Could not find order: ' . $order_id);
                    return;
                }

                switch ($status) {
                    case 'succeeded':
                        $was_completed = $order->has_status('completed');
                        $order->payment_complete($payment_id);

                        // payment_complete() only records the transaction ID while the
                        // order is still awaiting payment. If an earlier event already
                        // moved it to processing, record the first payment here so it
                        // is not later mistaken for a renewal.
                        if (!$was_completed && $order->get_transaction_id() === '') {
                            $order->set_transaction_id($payment_id);
                            $order->save();
                        }

                        $order->update_status('completed', __('Payment completed by Dodo Payments', 'dodo-payments-for-woocommerce'));

                        if (isset($payload['data']['subscription_id'])) {
                            $subscription_id = $payload['data']['subscription_id'];
                            $wc_subscription_id = Dodo_Payments_Subscription_DB::get_wc_subscription_id($subscription_id);

                            // Lazy mapping for checkout-sessions: rely on the
                            // wc_subscription_id metadata we attached when creating
                            // the checkout session.
                            if (!$wc_subscription_id) {
                                $wc_subscription_id = $this->resolve_wc_subscription_id_from_metadata($payload);

                                if ($wc_subscription_id) {
                                    Dodo_Payments_Subscription_DB::save_mapping($wc_subscription_id, $subscription_id);
                                }
                            }

                            $subscription = null;
                            if ($wc_subscription_id && function_exists('wcs_get_subscription')) {
                                $subscription = wcs_get_subscription($wc_subscription_id);
                            }

                            if (!$subscription) {
                                error_log(
                                    'Dodo Payments: Could not find WooCommerce subscription '
                                    . $wc_subscription_id
                                    . ' for subscription ID '
                                    . $subscription_id
                                );
                                return;
                            }

                            // The initial payment pays the parent order, and webhook
                            // deliveries can be retried: only create a renewal order
                            // for a payment that no order of this subscription has yet.
                            if ($this->subscription_has_payment($subscription, $payment_id)) {
                                break;
                            }

                            $dodo_subscription = $this->dodo_payments_api->get_subscription($subscription_id);

                            $this->create_renewal_order($subscription, $payment_id);
                        }

                        break;

                    case 'failed':
                        $order->update_status('failed', __('Payment failed by Dodo Payments', 'dodo-payments-for-woocommerce'));
                        wc_increase_stock_levels($order_id);
                        break;

                    case 'cancelled':
                        $order->update_status('cancelled', __('Payment cancelled by Dodo Payments', 'dodo-payments-for-woocommerce'));
                        wc_increase_stock_levels($order_id);
                        break;

                    case 'processing':
                    default:
                        $order->update_status('processing', __('Payment processing by Dodo Payments', 'dodo-payments-for-woocommerce'));
                        break;
                }
            }

            /**
             * Handle refund webhook events
             *
             * @param array $payload
             * @param string $status
             * @return void
             */
            private function handle_refund_webhook($payload, $status)
            {
                $payment_id = $payload['data']['payment_id'];
                $order_id = Dodo_Payments_Payment_DB::get_order_id($payment_id);

                if (!$order_id) {
                    $order_id = $this->resolve_order_id_from_metadata($payload);

                    if ($order_id) {
                        Dodo_Payments_Payment_DB::save_mapping($order_id, $payment_id);
                    }
                }

                if (!$order_id) {
                    error_log('Dodo Payments: Could not find order for payment: ' . $payment_id);
                    return;
                }

                $order = wc_get_order($order_id);

                if (!$order) {
                    error_log('Dodo Payments: Could not find order: ' . $order_id);
                    return;
                }

                $order->add_order_note(
                    sprintf(
                        // translators: %1$s: Webhook type
                        __('Refund webhook received from Dodo Payments: %1$s', 'dodo-payments-for-woocommerce'),
                        $payload['type']
                    )
                );

                switch ($status) {
                    case 'succeeded':
                        $order->update_status('refunded', __('Payment refunded by Dodo Payments', 'dodo-payments-for-woocommerce'));

                        $order->add_order_note(
                            sprintf(
                                // translators: %1$s: Payment ID, %2$s: Refund ID
                                __('Refunded payment in Dodo Payments. Payment ID: %1$s, Refund ID: %2$s', 'dodo-payments-for-woocommerce'),
                                $payment_id,
                                $payload['data']['refund_id']
                            )
                        );
                        break;

                    case 'failed':
                        $order->add_order_note(
                            sprintf(
                                // translators: %1$s: Payment ID, %2$s: Refund ID
                                __('Refund failed in Dodo Payments. Payment ID: %1$s, Refund ID: %2$s', 'dodo-payments-for-woocommerce'),
                                $payment_id,
                                $payload['data']['refund_id']
                            )
                        );
                        break;
                }
            }

            /**
             * Handle subscription webhook events
             *
             * @param array $payload
             * @param string $status
             * @return void
             */
            private function handle_subscription_webhook($payload, $status)
            {
                if (!class_exists('WC_Subscriptions')) {
                    return;
                }

                $subscription_id = $payload['data']['subscription_id'];
                $wc_subscription_id = Dodo_Payments_Subscription_DB::get_wc_subscription_id($subscription_id);

                // Fallback for checkout-sessions flow: the mapping is created
                // lazily from the metadata we attached on the checkout session.
                if (!$wc_subscription_id) {
                    $wc_subscription_id = $this->resolve_wc_subscription_id_from_metadata($payload);

                    if ($wc_subscription_id) {
                        Dodo_Payments_Subscription_DB::save_mapping($wc_subscription_id, $subscription_id);
                    }
                }

                if (!$wc_subscription_id) {
                    error_log('Dodo Payments: Could not find WooCommerce subscription for Dodo subscription: ' . $subscription_id);
                    return;
                }

                $subscription = wcs_get_subscription($wc_subscription_id);

                if (!$subscription) {
                    error_log('Dodo Payments: Could not find WooCommerce subscription: ' . $wc_subscription_id);
                    return;
                }

                switch ($status) {
                    case 'active':
                        $subscription->update_status(
                            'active',
                            sprintf(
                                // translators: %1$s: Subscription ID
                                __('Subscription activated by Dodo Payments: %1$s', 'dodo-payments-for-woocommerce'),
                                $subscription_id
                            )
                        );
                        break;

                    case 'renewed':
                        $subscription->add_order_note(
                            __('Subscription renewed by Dodo Payments', 'dodo-payments-for-woocommerce')
                        );
                        // doesn't do anything yet
                        $this->handle_subscription_renewal($subscription);
                        break;

                    case 'on_hold':
                    case 'paused':
                        $subscription->update_status('on-hold', __('Subscription paused by Dodo Payments', 'dodo-payments-for-woocommerce'));
                        break;

                    case 'cancelled':
                        $subscription->update_status('cancelled', __('Subscription cancelled by Dodo Payments', 'dodo-payments-for-woocommerce'));
                        break;

                    case 'failed':
                        $subscription->update_status('on-hold', __('Subscription payment failed in Dodo Payments', 'dodo-payments-for-woocommerce'));
                        break;

                    case 'expired':
                        $subscription->update_status('expired', __('Subscription expired in Dodo Payments', 'dodo-payments-for-woocommerce'));
                        break;

                    default:
                        $subscription->add_order_note(
                            sprintf(
                                // translators: %1$s: Webhook type
                                __('Subscription webhook received from Dodo Payments: %1$s', 'dodo-payments-for-woocommerce'),
                                $payload['type']
                            )
                        );
                        break;
                }
            }

            /**
             * Handle subscription renewal
             *
             * @param WC_Subscription $subscription
             * @return void
             */
            private function handle_subscription_renewal($subscription)
            {
                // Does nothing as we're handling renewal from the 'payment.succeeded' webhook
                // TODO: handle renewal from the 'subscription.renewed' webhook when
                // it includes the `payment_id` and pass it to `$order->payment_complete($payment_id)`.
                // This will help the merchant link the renewal order to the payment ID.
            }

            /**
             * Check whether a Dodo payment is already recorded on the subscription's
             * parent or renewal orders.
             *
             * @param WC_Subscription $subscription
             * @param string $payment_id
             * @return bool
             */
            private function subscription_has_payment($subscription, $payment_id)
            {
                $related_orders = $subscription->get_related_orders('all', array('parent', 'renewal'));

                foreach ($related_orders as $related_order) {
                    if ($related_order && $related_order->get_transaction_id() === $payment_id) {
                        return true;
                    }
                }

                return false;
            }

            /**
             * Create a renewal order for a subscription
             *
             * @param WC_Subscription $subscription
             * @param string $payment_id
             * @return void
             */
            private function create_renewal_order($subscription, $payment_id)
            {
                if (function_exists('wcs_create_renewal_order')) {
                    $renewal_order = wcs_create_renewal_order($subscription);
                    if ($renewal_order) {
                        $renewal_order->payment_complete($payment_id);
                        $renewal_order->set_payment_method(wc_get_payment_gateway_by_order($subscription));

                        $renewal_order->update_status('completed');
                        $subscription->add_order_note(__('Subscription renewed by Dodo Payments', 'dodo-payments-for-woocommerce'));
                    }
                }
            }

            /**
             * Resolve a WooCommerce order ID from the metadata attached to a webhook payload.
             *
             * The checkout-sessions API does not return payment_id/subscription_id at
             * creation time, so we attach `wc_order_id` to the session's metadata and
             * read it back here to bootstrap the local DB mapping on the first webhook.
             *
             * @param array $payload Webhook payload.
             * @return int|null
             */
            private function resolve_order_id_from_metadata($payload)
            {
                if (!isset($payload['data']['metadata']) || !is_array($payload['data']['metadata'])) {
                    return null;
                }

                $metadata = $payload['data']['metadata'];

                if (!isset($metadata['wc_order_id'])) {
                    return null;
                }

                $order_id = (int) $metadata['wc_order_id'];
                if ($order_id <= 0) {
                    return null;
                }

                if (!wc_get_order($order_id)) {
                    return null;
                }

                return $order_id;
            }

            /**
             * Resolve a WooCommerce subscription ID from the metadata attached to a webhook payload.
             *
             * @param array $payload Webhook payload.
             * @return int|null
             */
            private function resolve_wc_subscription_id_from_metadata($payload)
            {
                if (!isset($payload['data']['metadata']) || !is_array($payload['data']['metadata'])) {
                    return null;
                }

                $metadata = $payload['data']['metadata'];

                if (!isset($metadata['wc_subscription_id'])) {
                    return null;
                }

                $wc_subscription_id = (int) $metadata['wc_subscription_id'];
                if ($wc_subscription_id <= 0) {
                    return null;
                }

                if (!function_exists('wcs_get_subscription') || !wcs_get_subscription($wc_subscription_id)) {
                    return null;
                }

                return $wc_subscription_id;
            }

            /**
             * Consume webhook silently by setting 200 status
             *
             * @return void
             */
            private function consume_webhook_silently()
            {
                status_header(200);
            }
        }
    }
}

add_filter('woocommerce_payment_gateways', 'dodo_payments_add_gateway_class_to_woo');
function dodo_payments_add_gateway_class_to_woo($gateways)
{
    $gateways[] = 'Dodo_Payments_WC_Gateway';
    return $gateways;
}
