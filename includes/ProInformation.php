<?php
namespace CottonCreativeStudio\CCSBrowser;
defined('ABSPATH') || exit;
?>
<div class="wrap ccs-admin-theme">
    <header class="ccs-masthead">
        <img class="ccs-masthead-mark" src="<?php echo esc_url(plugins_url('assets/ccs-mark.png', FILE)); ?>" width="179" height="90" alt="">
        <div class="ccs-masthead-identity">
            <span class="ccs-masthead-company">Cotton Creative Studio</span>
            <h1 class="ccs-masthead-product"><?php esc_html_e('CCSBrowser Pro', 'ccs-browser'); ?></h1>
        </div>
    </header>
    <section class="ccsb-pro-summary" aria-labelledby="ccsb-pro-price">
    <h2 id="ccsb-pro-price"><?php esc_html_e('$19.99 USD one-time purchase', 'ccs-browser'); ?></h2>
    <p><?php echo Edition::pro()
        ? esc_html__('CCSBrowser Pro is active on this site.', 'ccs-browser')
        : esc_html__('Pro is a separate extension. It adds advanced media tools to your existing folders and library.', 'ccs-browser'); ?></p>
    <ul class="ul-disc">
        <li><?php esc_html_e('Gallery view, Quick Look, and expanded media details', 'ccs-browser'); ?></li>
        <li><?php esc_html_e('Folder colors, favorites, tags, Smart Folders, and advanced search', 'ccs-browser'); ?></li>
        <li><?php esc_html_e('Batch editing, recoverable replacement, duplicate detection, and ZIP downloads', 'ccs-browser'); ?></li>
        <li><?php esc_html_e('Organized editor pickers and cross-site organization transfer', 'ccs-browser'); ?></li>
    </ul>
    <p><?php esc_html_e('Your media and folders stay in place when you add Pro. There is no subscription.', 'ccs-browser'); ?></p>
    <a class="button" href="<?php echo esc_url(Admin::url()); ?>"><?php esc_html_e('Back to CCSBrowser', 'ccs-browser'); ?></a>
    </section>
</div>
