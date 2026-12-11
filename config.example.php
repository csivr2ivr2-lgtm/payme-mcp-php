<?php
// Copy OUTSIDE public_html as payme-mcp-config.php. Never commit populated values.
return [
 'seller_id'=>'',
 'environment'=>'sandbox',
 'resource_url'=>'https://mcp.ivrphone.org/mcp',
 'oauth_issuer'=>'',
 'oauth_allowed_sub'=>'',
 'oauth_public_key'=>'', // RSA 2048+ public PEM of OAuth provider's signing key
];
