<?php
/**
 * Shared free-tier "this feature is Pro-only" notice — the lighter-weight
 * plain-description variant used directly under a single checkbox (as
 * opposed to partial-upsell-notice.php's boxed .notice.notice-info, used
 * when a whole picker/panel is replaced). The including file must set both
 * $deployguard_upsell_notice_key (a Strings key) and
 * $deployguard_upsell_notice_margin (this call site's own "Npx 0 0 24px"
 * value, since indentation depth varies slightly by surrounding section)
 * immediately before requiring this partial — see wizard.php's call sites.
 */
defined('ABSPATH') || exit;

use DeployGuard\Strings;
?>
<p class="description" style="margin:<?php echo esc_attr($deployguard_upsell_notice_margin); ?>">
    <?php echo esc_html(Strings::get($deployguard_upsell_notice_key)); ?>
    <a href="<?php echo esc_url(admin_url('admin.php?page=deployguard-settings&tab=upgrade')); ?>"><?php echo esc_html(Strings::get('upgrade_to_pro')); ?></a>
</p>
