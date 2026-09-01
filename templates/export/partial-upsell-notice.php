<?php
/**
 * Shared free-tier "this feature is Pro-only" notice — used inside a wizard
 * step's DG_UPSELL else-branch (Free build only; wporg strips the whole
 * DG_UPSELL block this sits in, so this partial never renders there). The
 * including file must set $deployguard_upsell_notice_key to a Strings key
 * immediately before requiring this partial — see wizard.php's call sites.
 */
defined('ABSPATH') || exit;

use DeployGuard\Strings;
?>
<div class="notice notice-info inline">
    <p>
        <?php echo esc_html(Strings::get($deployguard_upsell_notice_key)); ?>
        <a href="<?php echo esc_url(admin_url('admin.php?page=deployguard-settings&tab=upgrade')); ?>"><?php echo esc_html(Strings::get('upgrade_to_pro')); ?></a>
    </p>
</div>
