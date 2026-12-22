<?php defined('ABSPATH') || exit(); ?>
<div class="payment-confirmation-container success" style="display: block !important;">
    <div class="icon-wrapper">
        <img
                src="<?php echo plugin_dir_url(__FILE__) . '../img/success.svg'; ?>"
                alt="Icon"/>
    </div>
    <div class="message">
        <p class="title"><?php esc_html_e('Payment completed successfully!', 'tpay') ?></p>
        <p class="subtitle"><?php esc_html_e('Thank you for using Tpay.', 'tpay') ?></p>
    </div>
    <div class="underline"></div>
</div>
