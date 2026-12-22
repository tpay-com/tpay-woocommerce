<?php defined('ABSPATH') || exit(); ?>
<div class="tpay-pbl-container">
    <div class="separator"></div>
    <ul class="pbl-error woocommerce-error" role="alert">
        <li><?php esc_html_e('Choose payment method.', 'tpay') ?></li>
    </ul>
    <div class="tpay-pbl">
        <?php foreach ($list as $item): ?>
            <label class="tpay-item" data-groupID="<?php echo esc_attr($item->id) ?>">
                <input class="tpay-item" name="tpay-channel-id" type="radio" value="<?php echo esc_attr($item->id) ?>"/>
                <div>
                    <div>
                        <div class="tpay-group-logo-holder">
                            <img src="<?php echo esc_url($item->image->url) ?>" class="tpay-group-logo"
                                 alt="<?php echo esc_attr($item->name) ?>">
                        </div>
                        <span class="name"><?php echo esc_html($item->name) ?></span>
                    </div>
                </div>
            </label>
        <?php endforeach; ?>
    </div>
    <?php echo $agreements ?>
</div>
