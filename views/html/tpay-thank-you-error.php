<?php defined('ABSPATH') || exit(); ?>
<div class="payment-confirmation-container error" style="display: block !important;">
    <div class="icon-wrapper">
        <img
                src="<?php echo plugin_dir_url(__FILE__) . '../img/warning.svg'; ?>"
                alt="Icon" />
    </div>
    <div class="message">
        <p class="title"><?php esc_html_e('Payment error', 'tpay') ?>!</p>
    </div>
    <div class="underline"></div>
</div>