<?php

namespace Camoo\Pay\WooCommerce;

use Camoo\Pay\WooCommerce\Admin\Enum\MediaEnum;
use Camoo\Pay\WooCommerce\Admin\Enum\MetaKeysEnum;
use Camoo\Payment\Api\AccountApi;
use Camoo\Payment\Api\PaymentApi;
use Camoo\Payment\Enum\Status;
use Camoo\Payment\Http\Client;
use Camoo\Payment\Models\Account;
use Camoo\Payment\Models\Payment;
use Exception;
use Throwable;

use function wc_add_notice;

use WC_Geolocation;
use WC_Order;
use WC_Payment_Gateway;
use WP_REST_Request;
use WP_REST_Response;

defined('ABSPATH') || exit;

class WC_CamooPay_Gateway extends WC_Payment_Gateway
{
    private string $consumerKey;

    private string $consumerSecret;

    private ?string $instructions;

    private bool $testMode;

    private Logger\Logger $logger;

    public function __construct()
    {
        $this->icon = null;
        $this->has_fields = true;
        $this->id = Plugin::WC_CAMOO_PAY_GATEWAY_ID;

        $this->init_form_fields();
        $this->init_settings();

        $this->title = esc_html($this->get_option('title'));
        $this->description = esc_html($this->get_option('description'));
        $this->method_title = esc_html($this->get_option('method_title') ?: Plugin::DEFAULT_TITLE);
        $this->method_description = esc_html($this->get_option('description'));
        $this->enabled = sanitize_text_field($this->get_option('enabled'));
        $this->testMode = 'yes' === sanitize_text_field($this->get_option('test_mode'));
        $this->instructions = esc_html($this->get_option('instructions'));

        $this->consumerKey = sanitize_text_field($this->get_option('camoo_pay_key') ?? '');
        $this->consumerSecret = sanitize_text_field($this->get_option('camoo_pay_secret') ?? '');
        $this->registerHooks();

        $this->logger = new Logger\Logger($this->id, WP_DEBUG || $this->testMode);
    }

    public function init_form_fields()
    {
        $wc_camoo_pay_settings = [
            'enabled' => [
                'title' => esc_html__('Enable/Disable', 'camoo-pay-for-ecommerce'),
                'label' => esc_html__('Enable CamooPay for e-commerce Payment', 'camoo-pay-for-ecommerce'),
                'type' => 'checkbox',
                'description' => '',
                'default' => 'no',
            ],
            'title' => [
                'title' => esc_html__('Title', 'camoo-pay-for-ecommerce'),
                'type' => 'text',
                'description' => esc_html__('This controls the title which the user sees during checkout.', 'camoo-pay-for-ecommerce'),
                'default' => esc_html__('Mobile Money Payment Gateway', 'camoo-pay-for-ecommerce'),
                'desc_tip' => true,
            ],
            'description' => [
                'title' => esc_html__('Description', 'camoo-pay-for-ecommerce'),
                'type' => 'textarea',
                'description' => esc_html__(
                    'This controls the description which the user sees during checkout.',
                    'camoo-pay-for-ecommerce'
                ),
                'default' => esc_html__(
                    'Accept payments via Mobile Money with CamooPay, the e-commerce payment gateway.',
                    'camoo-pay-for-ecommerce'
                ),
                'desc_tip' => true,
            ],
            'instructions' => [
                'title' => esc_html__('Instructions', 'camoo-pay-for-ecommerce'),
                'type' => 'textarea',
                'description' => esc_html__('Instructions that will be added to the thank you page and emails.', 'camoo-pay-for-ecommerce'),
                'default' => esc_html__('Secured Payment with CamooPay for e-commerce.', 'camoo-pay-for-ecommerce'),
                'desc_tip' => true,
            ],
            'camoo_pay_currency' => [
                'title' => esc_html__('Currency', 'camoo-pay-for-ecommerce'),
                'label' => esc_html__('CamooPay Currency', 'camoo-pay-for-ecommerce'),
                'type' => 'select',
                'description' => esc_html__('Define the currency to place your payments', 'camoo-pay-for-ecommerce'),
                'default' => 'XAF',
                'options' => ['XAF' => __('CFA-Franc BEAC', 'camoo-pay-for-ecommerce')],
                'desc_tip' => true,
            ],
            'api_details' => [
                'title' => esc_html__('API credentials', 'camoo-pay-for-ecommerce'),
                'type' => 'title',
                'description' => wp_kses(
                    esc_attr__(
                        'Enter your CamooPay for e-commerce API credentials to process Payments via CamooPay for e-commerce. Learn how to access your ',
                        'camoo-pay-for-ecommerce'
                    ) .
                    '<a href="' . esc_url('https://www.camoo.cm/faq/') . '" target="_blank" rel="noopener noreferrer">' .
                    esc_attr__('CamooPay for e-commerce API Credentials', 'camoo-pay-for-ecommerce') . '</a>',
                    [
                        'a' => [
                            'href' => true,
                            'target' => true,
                            'rel' => true,
                        ],
                    ]
                ),
            ],
            'camoo_pay_key' => [
                'title' => esc_html__('Consumer Key', 'camoo-pay-for-ecommerce'),
                'type' => 'text',
                'description' => esc_html__('Get your API Consumer Key from CamooPay for e-commerce.', 'camoo-pay-for-ecommerce'),
                'default' => '',
                'desc_tip' => true,
            ],
            'camoo_pay_secret' => [
                'title' => esc_html__('Consumer Secret', 'camoo-pay-for-ecommerce'),
                'type' => 'password',
                'description' => esc_html__('Get your API Consumer Secret from CamooPay for e-commerce.', 'camoo-pay-for-ecommerce'),
                'default' => '',
                'desc_tip' => true,
            ],
        ];
        $this->form_fields = apply_filters('wc_camoo_pay_settings', $wc_camoo_pay_settings);
    }

    public function validate_fields()
    {
        if ('yes' === $this->enabled) {

            $postData = $this->get_post_data();
            $phone = sanitize_text_field(wp_unslash($postData['camoo_pay_phone_number'] ?? ''));
            if (empty($phone)) {
                wc_add_notice(
                    esc_html__('Mobile Money number is required.', 'camoo-pay-for-ecommerce'),
                    'error'
                );

                return false;
            }

            if (!preg_match('/^\d{9}$/', $phone)) {
                wc_add_notice(esc_html__(
                    'Invalid Mobile Money number format. Please enter a valid 9-digit phone number.',
                    'camoo-pay-for-ecommerce'
                ), 'error');

                return false;
            }
        }

        return true;
    }

    /** Display the phone number field in the payment form. */
    public function payment_fields(): void
    {
        if ('yes' === $this->enabled) {
            // Display the phone number field only if CamooPay is selected
            echo '<div class="form-row form-row-wide validate-required validate-phone" style="margin-bottom: 20px;">
                <label for="camoo_pay_phone_number" style="font-size: 14px; font-weight: bold;">' .
                esc_html__('Mobile Money number', 'camoo-pay-for-ecommerce') .
                ' <span class="required" style="color: red;">*</span></label>
                <span class="woocommerce-input-wrapper" style="width: 100%; display: flex; justify-content: center;">
                <input type="number" class="input-text camoo-pay-phone-input" name="camoo_pay_phone_number" id="camoo_pay_phone_number"
                autocomplete="tel"
                aria-required="true"
                autocapitalize="off"
                maxlength="9"
                placeholder="' . esc_html__('Enter your Mobile Money number', 'camoo-pay-for-ecommerce') . '" 
                />
                </span>
              </div>';

            $icon_momo = '';

            $attachment_id = get_option(MediaEnum::MOMO_IMAGE->value);
            if ($attachment_id) {
                $icon_momo = wp_get_attachment_image(
                    sanitize_text_field($attachment_id),
                    'thumbnail',
                    false,
                    [
                        'class' => 'camoo-pay-mobile-money-phone-number',
                        'alt' => esc_attr__('Mobile Money Payment', 'camoo-pay-for-ecommerce'),
                        'title' => esc_attr__('Pay with Cameroon Orange or MTN Mobile Money', 'camoo-pay-for-ecommerce'),
                    ]
                );
            }

            // Add the image to emphasize the Mobile Money payment option, with tooltip
            echo '<div class="camoo-pay-mobile-money-phone-number">
                 ' . wp_kses_post($icon_momo) . '
              </div>';
        }
    }

    public function process_admin_options(): bool
    {
        $postData = $this->get_post_data();
        $consumerKey = sanitize_text_field($postData['woocommerce_wc_camoo_pay_camoo_pay_key']);
        $consumerSecret = sanitize_text_field($postData['woocommerce_wc_camoo_pay_camoo_pay_secret']);
        $client = Client::create(trim($consumerKey), trim($consumerSecret));
        $accountApi = new AccountApi($client);
        $account = null;
        try {
            $account = $accountApi->get();
        } catch (Throwable $exception) {
            $this->logger->error(__FILE__, __LINE__, $exception->getMessage());
            $this->add_error(__('Invalid API credentials', 'camoo-pay-for-ecommerce'));
        }

        $saved = false;
        if ($account instanceof Account) {
            $saved = parent::process_admin_options();
            $this->logger->info(
                __FILE__,
                __LINE__,
                __('CamooPay for WooCommerce setup successfully', 'camoo-pay-for-ecommerce')
            );

        } else {
            $this->logger->error(
                __FILE__,
                __LINE__,
                __(
                    'CamooPay for WooCommerce could not be setup. Please check your API credentials.',
                    'camoo-pay-for-ecommerce'
                )
            );
        }

        return $saved;
    }

    public function process_payment($order_id)
    {
        try {
            $wcOrder = $this->getWcOrder($order_id);
            $merchantReferenceId = wp_generate_uuid4();

            // Handle a guest checkout scenario (unlogged-in user)
            if (!is_user_logged_in()) {
                // For unlogged-in users, retrieve details from the payment form
                $postData = $this->get_post_data();
                $firstName = sanitize_text_field($postData['billing_first_name'] ?? $wcOrder->get_billing_first_name());
                $lastName = sanitize_text_field($postData['billing_last_name'] ?? $wcOrder->get_billing_last_name());
                $email = sanitize_email($postData['billing_email'] ?? $wcOrder->get_billing_email());
                $phoneNumber = sanitize_text_field($postData['billing_phone'] ?? $wcOrder->get_billing_phone());

                // Update the WooCommerce order with guest details
                $wcOrder->set_billing_first_name($firstName);
                $wcOrder->set_billing_last_name($lastName);
                $wcOrder->set_billing_email($email);
                $wcOrder->set_billing_phone($phoneNumber);
            }

            // Prepare order data
            $orderData = $this->prepareOrderData($wcOrder, $merchantReferenceId);

            $orderData['shopping_cart_details'] = wp_json_encode($orderData['shopping_cart_details']);
            $payment = $this->placeOrder($orderData);

            $this->handleOrderResponse($wcOrder, $payment);

            $status = Status::tryFrom(strtoupper($payment?->status ?? ''));
            $fallbackStatus = $payment === null ? Status::FAILED : Status::IN_PROGRESS;
            $status = $status ?? $fallbackStatus;

            $wcOrder->update_meta_data(MetaKeysEnum::PAYMENT_MERCHANT_TRANSACTION_ID->value, sanitize_text_field($merchantReferenceId));
            $wcOrder->update_meta_data(MetaKeysEnum::PAYMENT_ORDER_STATUS->value, sanitize_text_field($status->value));
            $wcOrder->update_meta_data(
                MetaKeysEnum::PAYMENT_BUYER_IP->value,
                sanitize_text_field(WC_Geolocation::get_ip_address())
            );
            $wcOrder->update_meta_data(
                MetaKeysEnum::BUYER_MOBILE_MONEY_NUMBER->value,
                sanitize_text_field(Plugin::anonymizePhoneNumber($orderData['phone_number']))
            );

            // Add the notice if the payment is successful
            if ($payment !== null) {
                wc_add_notice(
                    __('Thank you for your order. Please check your phone for payment instructions.', 'camoo-pay-for-ecommerce'),
                    'notice'
                );
                $wcOrder->update_meta_data(MetaKeysEnum::CAMOO_PAYMENT_TRANSACTION_ID->value, $payment->id);
            }
            $wcOrder->save();

            // Return to site
            $returnData = [
                'result' => $payment === null ? 'failure' : 'success',
                'redirect' => $this->get_return_url($wcOrder),
            ];
            if ($returnData['result'] === 'failure') {
                $returnData['redirect'] = esc_url_raw(
                    add_query_arg(
                        [
                            'trx' => $merchantReferenceId,
                            'status' => strtolower($status->value),
                        ],
                        get_permalink(wc_get_page_id('shop'))
                    )
                );
            }

            return $returnData;
        } catch (Throwable $exception) {
            $this->logger->error(__FILE__, __LINE__, esc_html($exception->getMessage()));
            wc_add_notice(esc_html($exception->getMessage()), 'error');

            return [];
        } finally {
            Plugin::clearBlocksCheckoutPhone((int)$order_id);
        }
    }

    public function onNotification(?WP_REST_Request $request = null): WP_REST_Response
    {
        $merchantReferenceId = $request ? $request->get_param('trx') : filter_input(INPUT_GET, 'trx');
        $merchantReferenceId = sanitize_text_field((string)$merchantReferenceId);

        if (empty($merchantReferenceId) || !wp_is_uuid($merchantReferenceId)) {
            $this->logger->error(__FILE__, __LINE__, 'Invalid trx parameter: ' . esc_html($merchantReferenceId));

            return new WP_REST_Response([
                'status' => 'KO',
                'message' => 'Bad Request - Invalid trx parameter',
            ], 400);
        }

        $order = Plugin::getPaymentHistoryByReferenceId($merchantReferenceId);

        $orderId = (int)($order?->get_id() ?? 0);
        if (empty($orderId) || !($order instanceof WC_Order)) {
            $this->logger->error(__FILE__, __LINE__, 'onNotification:: Order Id not found');

            return new WP_REST_Response([
                'status' => 'KO',
                'message' => 'CamooPay Bad notification Request',
            ], 400);
        }

        // Idempotency: if order is already completed or processing, do not re-process
        if (in_array($order->get_status(), ['completed', 'processing'], true)) {
            $this->logger->info(
                __FILE__,
                __LINE__,
                sprintf('onNotification:: Order %d is already %s', $orderId, $order->get_status())
            );

            return new WP_REST_Response([
                'status' => 'OK',
                'message' => sprintf('Order %d is already %s', $orderId, $order->get_status()),
            ], 200);
        }

        $paymentIdParam = $request ? $request->get_param('payment_id') : filter_input(INPUT_GET, 'payment_id');
        $storedPtn = (string)$order->get_meta(MetaKeysEnum::CAMOO_PAYMENT_TRANSACTION_ID->value);

        if (!empty($paymentIdParam) && !empty($storedPtn) && (string)$paymentIdParam !== $storedPtn) {
            $this->logger->error(
                __FILE__,
                __LINE__,
                sprintf('onNotification:: Transaction ID mismatch: param %s vs stored %s', esc_html((string)$paymentIdParam), esc_html($storedPtn))
            );

            return new WP_REST_Response([
                'status' => 'KO',
                'message' => 'Transaction ID mismatch',
            ], 400);
        }

        $ptn = !empty($storedPtn) ? $storedPtn : (string)$paymentIdParam;
        if (empty($ptn)) {
            $this->logger->error(__FILE__, __LINE__, 'onNotification:: Provider transaction ID not found');

            return new WP_REST_Response([
                'status' => 'KO',
                'message' => 'Provider transaction ID not found',
            ], 400);
        }

        $paymentApi = Plugin::getPaymentApi();
        if ($paymentApi === null) {
            $this->logger->error(__FILE__, __LINE__, 'onNotification:: Missing API credentials');

            return new WP_REST_Response([
                'status' => 'KO',
                'message' => 'Internal Server Error - Missing API credentials',
            ], 500);
        }

        try {
            $verifiedPayment = $paymentApi->verify($ptn);
        } catch (Throwable $exception) {
            $this->logger->error(
                __FILE__,
                __LINE__,
                'onNotification:: Payment verification failed: ' . esc_html($exception->getMessage())
            );

            return new WP_REST_Response([
                'status' => 'KO',
                'message' => 'Error verifying payment status with provider',
            ], 502);
        }

        if ($verifiedPayment === null) {
            return new WP_REST_Response([
                'status' => 'KO',
                'message' => 'Payment verification returned empty',
            ], 502);
        }

        $oldStatus = $order->get_status();
        Plugin::processWebhookStatus(
            $order,
            strtolower($verifiedPayment->status),
            $merchantReferenceId,
            $verifiedPayment
        );

        $this->logger->info(
            __FILE__,
            __LINE__,
            'onNotification:: status ' . esc_html($verifiedPayment->status) . ' updates successfully'
        );

        return new WP_REST_Response([
            'status' => 'OK',
            'message' => sprintf(
                'CamooPay Status Updated From %s To %s',
                esc_html($oldStatus),
                esc_html($order->get_status())
            ),
        ], 200);
    }

    public function get_icon()
    {
        $attachment_id = get_option(MediaEnum::CAMOO_PAY_ICON->value);
        if ($attachment_id) {

            $icon_html = wp_get_attachment_image(
                sanitize_text_field($attachment_id),
                [
                    '444',
                    '40',
                ],
                false,
                [
                    'class' => 'camoo-pay-icon-checkout',
                    'alt' => esc_attr__('CamooPay for e-commerce acceptance mark', 'camoo-pay-for-ecommerce'),
                ]
            );

            // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
            return apply_filters('woocommerce_gateway_icon', $icon_html, $this->id);

        }

        $this->icon = plugin_dir_url(__FILE__) . 'assets/images/camoo-pay.png';

        return parent::get_icon();
    }

    /**
     * By default, the gateway does not support refunds at the moment.
     */
    public function can_refund_order($order): bool
    {
        return false;
    }

    public function render_thankyou_notice(int $order_id): void
    {
        $order = wc_get_order($order_id);
        if (!$order) {
            return;
        }

        // Show only while waiting for Mobile Money confirmation
        if (in_array($order->get_status(), ['pending', 'on-hold', 'processing'], true)) {
            echo '<p class="woocommerce-info">';
            echo esc_html__(
                'Awaiting CamooPay payment confirmation',
                'camoo-pay-for-ecommerce'
            );
            echo '</p>';
        }
    }

    private function registerHooks(): void
    {
        add_action('woocommerce_update_options_payment_gateways_' . $this->id, [$this, 'process_admin_options']);

        add_action(
            'woocommerce_thankyou_' . $this->id,
            [$this, 'render_thankyou_notice']
        );

        // ADD refund hook
    }

    private function getWcOrder(int $orderId): WC_Order
    {
        return wc_get_order(absint(wp_unslash($orderId)));
    }

    /**
     * @param array<string, mixed> $orderData
     *
     * @throws Exception
     */
    private function placeOrder(array $orderData): ?Payment
    {
        $client = Client::create($this->consumerKey, $this->consumerSecret);
        $paymentApi = new PaymentApi($client);

        try {
            $payment = $paymentApi->cashout($orderData);
        } catch (Exception $exception) {
            $this->logger->error(
                __FILE__,
                __LINE__,
                esc_html($exception->getMessage())
            );

            return null;
        }

        return $payment;
    }

    /**
     * Normalize the amount for XAF (FCFA BEAC) to ensure it's a valid multiple of 5,
     * but only adjust amounts that are not already divisible by 5.
     *
     * @param float $amount The amount to be normalized.
     *
     * @return float The normalized amount.
     */
    private function normalizeXafAmount(float $amount): float
    {
        // Check if the amount is divisible by 5
        if ($amount % 5 !== 0) {
            // Round the amount to the nearest multiple of 5
            return round($amount / 5) * 5;
        }

        // Return the amount as is if it's already divisible by 5
        return $amount;
    }

    /** @return array<string, mixed> */
    private function prepareOrderData(WC_Order $wcOrder, string $merchantReferenceId): array
    {
        $order_data = $wcOrder->get_data();
        $post_data = $this->get_post_data();
        $phone = $post_data['camoo_pay_phone_number']
            ?? Plugin::getBlocksCheckoutPhone($wcOrder->get_id())
            ?? '';
        $phoneNumber = Plugin::cleanUpPhone((string)$phone);
        if (!preg_match('/^\d{9}$/', $phoneNumber)) {
            throw new Exception(
                __('Invalid Mobile Money number format. Please enter a valid 9-digit phone number.', 'camoo-pay-for-ecommerce')
            );
        }

        $orderData = [
            'external_reference' => $merchantReferenceId,
            'phone_number' => $phoneNumber,
            'amount' => $this->normalizeXafAmount((float)$order_data['total']),
            'notification_url' => Plugin::get_webhook_url('notification'),
            'shopping_cart_details' => [
                'user_browser_data' => [
                    'platform' => 'WooCommerce/' . wc()->version,
                    'ip' => WC_Geolocation::get_ip_address(),
                    'user_agent' => wc_get_user_agent(),
                    'php_version' => PHP_VERSION,
                    'wc_camoo_pay_version' => Plugin::WC_CAMOO_PAY_DB_VERSION,
                    'wp_version' => get_bloginfo('version'),
                ],
                'email' => $order_data['billing']['email'],
                'customerName' => $order_data['billing']['first_name'] . ' ' . $order_data['billing']['last_name'],
                'description' => __('Payment from', 'camoo-pay-for-ecommerce') . ' ' . get_bloginfo('name'),
                'currency' => sanitize_text_field($this->get_option('camoo_pay_currency')),
                'langKey' => Plugin::getLanguageKey(),
                'items' => [],
            ],
        ];

        foreach ($wcOrder->get_items() as $item) {
            $product = $item->get_product();
            $orderData['shopping_cart_details']['items'][] = [
                'itemId' => $item->get_id(),
                'particulars' => $item->get_name(),
                'unitCost' => (float)$product->get_price(),
                'subTotal' => (float)$item->get_subtotal(),
                'quantity' => $item->get_quantity(),
            ];
        }

        return $orderData;
    }

    private function handleOrderResponse(WC_Order $wcOrder, ?Payment $payment = null): void
    {
        if (null === $payment) {
            return;
        }
        $wcOrder->update_status('on-hold', __('Awaiting CamooPay payment confirmation', 'camoo-pay-for-ecommerce'));
        WC()->cart->empty_cart();

        $wcOrder->add_order_note(
            __('Your order is under process. Thank you!', 'camoo-pay-for-ecommerce'),
            true
        );
    }
}
