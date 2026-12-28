<?php
// Brak hasel w repozytorium: token pochodzi z ukrytego ustawienia GitHub (Settings > Secrets > WEBFLOW_TOKEN_LUMINA).
return ['webflow_token' => trim((string) getenv('WEBFLOW_TOKEN_LUMINA'))];
