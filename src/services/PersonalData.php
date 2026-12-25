<?php

namespace wedevstudios\quickseo\services;

use Craft;
use craft\base\Component;
use craft\db\Query;
use craft\elements\User;
use craft\helpers\App;
use craft\helpers\Db;
use craft\helpers\Json;
use wedevstudios\quickseo\db\Table;
use wedevstudios\quickseo\helpers\State;
use wedevstudios\quickseo\helpers\StoredSettings;
use wedevstudios\quickseo\Plugin;

/**
 * What the plugin holds about a person: what a user did, and where alerts are sent. There's nothing about visitors, so
 * nothing to look for either.
 */
class PersonalData extends Component
{
    /** The tables that say which user something was. */
    private const TABLES = [
        'activity' => Table::ACTIVITY,
        'textsByAi' => Table::AI_USAGE,
        'suggestions' => Table::SUGGESTIONS,
        'imports' => Table::IMPORTS,
    ];

    /**
     * Everything about a person, for giving it to them.
     *
     * @return array<string, mixed> Empty lists where there's nothing
     */
    public function of(?User $user, string $email): array
    {
        $id = $user !== null ? (int)$user->id : null;
        $sites = array_column(Craft::$app->getSites()->getAllSites(true), 'handle', 'id');
        $rows = fn(string $name, array $columns): array => $id === null ? [] : array_map(static function(array $row) use ($sites): array {
            if (array_key_exists('siteId', $row)) {
                $row = ['site' => $sites[$row['siteId']] ?? null] + $row;
                unset($row['siteId']);
            }
            if (isset($row['data'])) {
                $row['data'] = Json::decodeIfJson($row['data']);
            }

            return $row;
        }, (new Query())->select($columns)->from(self::TABLES[$name])->where(['userId' => $id])->orderBy(['id' => SORT_ASC])->all());

        return [
            'user' => $id,
            'email' => $email,
            'getsAlerts' => in_array(mb_strtolower($email), array_map(mb_strtolower(...), Plugin::getInstance()->getAlerts()->emails()), true),
            'connectedGoogle' => $id !== null && (Plugin::getInstance()->getGoogle()->connection()['userId'] ?? null) === $id,
            'pausedAssistants' => $id !== null && (Plugin::getInstance()->getAssistants()->pause()['userId'] ?? null) === $id,
            'activity' => $rows('activity', ['dateCreated', 'siteId', 'elementId', 'source', 'agent', 'kind', 'action', 'subject', 'data']),
            'textsByAi' => $rows('textsByAi', ['day', 'siteId', 'requests', 'inputTokens', 'outputTokens']),
            'suggestions' => $rows('suggestions', ['dateCreated', 'siteId', 'elementId', 'property', 'state', 'text']),
            'imports' => $rows('imports', ['dateCreated', 'kind', 'isDryRun', 'state', 'dateFinished']),
        ];
    }

    /**
     * Takes the person out of all of it. What was done stays, without who did it, as when a user is deleted.
     *
     * @return array{number: int, getsAlerts: bool} How many entries it was in, and whether alerts still go there
     */
    public function forget(?User $user, string $email): array
    {
        $number = 0;
        if ($user !== null) {
            foreach (self::TABLES as $table) {
                $number += Db::update($table, ['userId' => null], ['userId' => $user->id], [], false);
            }
            foreach ([Google::STATE, Assistants::STATE] as $name) {
                $state = State::get($name);
                if (is_array($state) && (int)($state['userId'] ?? 0) === (int)$user->id) {
                    State::set($name, ['userId' => null] + $state);
                    $number++;
                }
            }
        }

        return ['number' => $number, 'getsAlerts' => $this->stopAlerts($email)];
    }

    /**
     * @return bool Whether alerts still go to the address, because the settings can't be changed here
     */
    private function stopAlerts(string $email): bool
    {
        $isIt = static fn(string $address): bool => mb_strtolower(trim($address)) === mb_strtolower($email);
        $getsThem = static fn(): bool => array_filter(Plugin::getInstance()->getAlerts()->emails(), $isIt) !== [];
        $setting = Plugin::getInstance()->getSettings()->alertEmails;
        // An address in an environment variable or a config file is for whoever looks after the server.
        $isStoredHere = (string)App::parseEnv($setting) === $setting && !isset(Craft::$app->getConfig()->getConfigFromFile(Plugin::HANDLE)['alertEmails']);
        if ($getsThem() && $isStoredHere && Craft::$app->getConfig()->getGeneral()->allowAdminChanges) {
            $others = array_filter(array_map(trim(...), explode(',', $setting)), static fn(string $address): bool => $address !== '' && !$isIt($address));
            StoredSettings::save(['alertEmails' => implode(', ', $others)]);
        }

        return $getsThem();
    }
}
