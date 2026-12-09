<?php
/**
 * AstraMedic public-page SEO config (NOT an SMTP/database secrets file).
 * Copy to /php/seo-config.php inside your custom website.
 * Pick ONE environment and URL for each deployment.
 */
return [
    // Set 'staging' on your protected staging installation; 'production' after go-live.
    // The supplied default 'local' intentionally does NOT enable live GTM.
    'environment' => 'local', // local | staging | production
    'base_url' => 'http://astramedic.local:8080',
    'gtm_id' => 'GTM-TC6WBG74',
    'default_og_image' => '/images/astramedic-default-og.jpg',
    'site_name' => 'AstraMedic Solutions',
    // Optional once you verify the actual token. Existing Google HTML file may suffice.
    'google_site_verification' => '',
    'bing_site_verification' => '',
];
