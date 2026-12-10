<?php

declare(strict_types=1);

return [
    // src/templates/_settings.twig
    'General' => 'Général',
    'The Weglot plugin is not available.' => 'Le plugin Weglot n’est pas disponible.',
    'API Key' => 'Clé API',
    'Enter your Weglot API key.' => 'Saisissez votre clé API Weglot.',
    'Activate Weglot' => 'Activer Weglot',
    'Register on Weglot' => 'S’inscrire sur Weglot',
    'New to Weglot?' => "Vous débutez avec Weglot\u{a0}?",
    'Get your free key in 2 minutes' => 'Obtenez votre clé gratuite en 2 minutes',
    'Original Language' => 'Langue d’origine',
    'Choose the original language of the site.' => 'Choisissez la langue d’origine du site.',
    'Destination Languages' => 'Langues de destination',
    'Quick access to Weglot dashboard' => 'Accès rapide au tableau de bord Weglot',
    'Translation list' => 'Liste des traductions',
    'Edit translations' => 'Modifier les traductions',
    'Go to Dashboard' => 'Aller au tableau de bord',
    'Translation Exclusions' => 'Exclusions de traduction',
    'Choose pages or blocks to exclude from translation' => 'Choisissez les pages ou les blocs à exclure de la traduction',
    'Block exclusion' => 'Exclusion de blocs',
    'Choose blocks to exclude via css selector' => 'Choisissez les blocs à exclure avec un sélecteur CSS',
    'URL exclusion' => 'Exclusion d’URL',
    'Choose words, pages or lang to exclude' => 'Choisissez les mots, les pages ou les langues à exclure',
    'Visual Editor' => 'Éditeur visuel',
    'Easily customize your translations' => 'Personnalisez facilement vos traductions',
    'Switcher Editor' => 'Éditeur du sélecteur de langue',
    'Easily customize your language switcher(s)' => 'Personnalisez facilement votre ou vos sélecteurs de langue',
    'Language model' => 'Modèle de langage',
    'Personalize tone for better translations' => 'Personnalisez le ton pour de meilleures traductions',
    'Language switcher' => 'Sélecteur de langue',
    "Show Weglot's language switcher" => 'Afficher le sélecteur de langue Weglot',
    "Loads Weglot's JavaScript language switcher, and any other switchers set up in your Weglot dashboard. Turn off when your templates render their own switcher with `craft.weglot.languages`." => 'Charge le sélecteur de langue JavaScript de Weglot, ainsi que les autres sélecteurs configurés dans votre tableau de bord Weglot. Désactivez cette option lorsque vos templates affichent leur propre sélecteur avec `craft.weglot.languages`.',
    'Dynamics' => 'Contenu dynamique',
    'Enable dynamics' => 'Activer la traduction du contenu dynamique',
    'Injects Weglot in the <head> and enables dynamic translation.' => 'Injecte Weglot dans le <head> et active la traduction dynamique.',
    'Integrations' => 'Intégrations',
    'Enable Algolia Integration' => 'Activer l’intégration Algolia',
    'Intercepts and translates Algolia search requests through Weglot proxy.' => 'Intercepte et traduit les requêtes de recherche Algolia via le proxy Weglot.',
    'Need to start over? You can reset your Weglot configuration and reconnect with a different API key.' => "Besoin de repartir de zéro\u{a0}? Vous pouvez réinitialiser votre configuration Weglot et vous reconnecter avec une autre clé API.",
    'Reset configuration' => 'Réinitialiser la configuration',
    'Are you sure?' => "Êtes-vous sûr\u{a0}?",
    'This will clear your API key and all cached Weglot settings. You will need to reconfigure the plugin from scratch.' => 'Cela supprimera votre clé API et tous les paramètres Weglot en cache. Vous devrez reconfigurer le plugin depuis le début.',
    'Yes, reset' => 'Oui, réinitialiser',
    'Cancel' => 'Annuler',
    'Close' => 'Fermer',
    'Well done! Your website is now multilingual.' => "Bravo\u{a0}! Votre site est désormais multilingue.",
    'Go to your website: there is a language switcher at the bottom right. Try it!' => "Rendez-vous sur votre site\u{a0}: un sélecteur de langue se trouve en bas à droite. Essayez-le\u{a0}!",
    'Go to my front page' => 'Aller sur ma page d’accueil',
    'Next step, customize the language button as you want and manually edit your translations directly in your Weglot account.' => "Prochaine étape\u{a0}: personnalisez le bouton de langue comme vous le souhaitez et modifiez manuellement vos traductions directement dans votre compte Weglot.",

    // src/resources-src/js/admin.js (also listed in AdminAsset::JS_TRANSLATIONS)
    'Please enter an API key.' => 'Veuillez saisir une clé API.',
    'Checking...' => 'Vérification…',
    'Communication error with the server.' => 'Erreur de communication avec le serveur.',
    'Success! The API key is valid.' => "Succès\u{a0}! La clé API est valide.",
    'The API key is invalid.' => 'La clé API n’est pas valide.',
    'Resetting…' => 'Réinitialisation…',
    'An error occurred. Please try again.' => 'Une erreur est survenue. Veuillez réessayer.',

    // src/Plugin.php
    'Weglot settings synchronized successfully.' => 'Paramètres Weglot synchronisés avec succès.',
    'Weglot synchronization failed ({code}).' => 'Échec de la synchronisation Weglot ({code}).',
    'Error while synchronizing Weglot.' => 'Erreur lors de la synchronisation Weglot.',

    // src/models/Settings.php, src/services/UserApiService.php
    'Invalid API Key.' => 'Clé API non valide.',
    'Could not validate the API key at this time.' => 'Impossible de valider la clé API pour le moment.',
    'API key cannot be empty.' => 'La clé API ne peut pas être vide.',
    'Invalid JSON response from API.' => 'Réponse JSON de l’API non valide.',
    'API request failed with status {status}: {reason}' => "La requête API a échoué avec le statut {status}\u{a0}: {reason}",
    'API request failed.' => 'La requête API a échoué.',

    // src/jobs/RefreshWeglotSlugsJob.php
    'Fetching Weglot translated slugs' => 'Récupération des slugs traduits Weglot',
];
