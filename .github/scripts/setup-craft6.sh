#!/usr/bin/env bash
# Creates a Craft 6 beta site with the Yii 2 adapter and links this plugin into it, for CI.
# Usage: setup-craft6.sh <plugin-path> <craft6-path>
set -euo pipefail
PLUGIN="$1"
SITE="$2"

composer create-project "craftcms/craft:^6.0.0-beta.1" "$SITE" --stability=beta --no-scripts --no-install --no-interaction --no-progress
cd "$SITE"
rm -f composer.json && mv composer.json.default composer.json
composer install --no-interaction --no-progress
cp .env.example .env
php artisan key:generate --ansi
composer config --no-plugins allow-plugins.yiisoft/yii2-composer true
composer config --no-plugins allow-plugins.pestphp/pest-plugin true
composer config repositories.plugin "{\"type\":\"path\",\"url\":\"$PLUGIN\",\"options\":{\"symlink\":true}}"
composer require "craftcms/yii2-adapter:^6.0.0-beta.5" "wedevstudios/craft-quick-seo:*@dev" -W --no-interaction --no-progress
composer require --dev "pestphp/pest:^4.0 || ^5.0" "vlucas/phpdotenv:^5.4" "phpstan/phpstan:^2.1" -W --no-interaction --no-progress
