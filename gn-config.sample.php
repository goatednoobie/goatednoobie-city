<?php
// GoatedNoobie City sign-in settings.
// Copy this file to gn-config.php ONE FOLDER ABOVE public_html (next to it, not inside it),
// then paste the IDs and secrets from the Kick, Google and Facebook developer apps.
// Never put the real file inside public_html or in the GitHub repository.
return [
    'base_url' => 'https://goatednoobie.live',
    'kick'     => ['client_id' => '', 'client_secret' => ''],
    'google'   => ['client_id' => '', 'client_secret' => ''],
    'facebook' => ['client_id' => '', 'client_secret' => ''],
    // Live visitors: Supabase project URL + the PUBLIC anon (or sb_publishable_...) key. Never the secret/service_role key.
    'supabase' => ['url' => '', 'anon_key' => ''],
];
