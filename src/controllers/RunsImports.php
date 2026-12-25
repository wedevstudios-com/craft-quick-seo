<?php

namespace wedevstudios\quickseo\controllers;

use Craft;
use wedevstudios\quickseo\helpers\Compat;
use wedevstudios\quickseo\Plugin;
use wedevstudios\quickseo\services\Imports;
use yii\web\BadRequestHttpException;
use yii\web\Response;

/**
 * What the screens with imports share: how far one is, what came of it, stopping it, and doing what a check has tried.
 *
 * @phpstan-import-type Run from Imports
 */
trait RunsImports
{
    /**
     * Which import a request is about.
     */
    abstract protected function kind(): string;

    /**
     * Whose runs there are to see; null for everybody's.
     */
    abstract protected function owner(): ?int;

    /**
     * How far an import is, asked every few seconds while it runs.
     */
    public function actionProgress(): Response
    {
        $this->requireAcceptsJson();

        return $this->asJson($this->state(Plugin::getInstance()->getImports()->latest($this->kind(), $this->owner())));
    }

    /**
     * Does what the last check has tried.
     */
    public function actionImport(): Response
    {
        $this->requirePostRequest();
        $this->requireAcceptsJson();
        $imports = Plugin::getInstance()->getImports();
        $kind = $this->kind();
        $latest = $imports->latest($kind, $this->owner());
        // Only what somebody has seen the result of.
        if ($latest === null || !$latest['isDryRun'] || $latest['id'] !== (int)$this->request->getRequiredBodyParam('id')) {
            throw new BadRequestHttpException(Craft::t('quick-seo', 'This check isn’t the last one any more. Check again.'));
        }
        $id = $imports->repeat($latest['id'], $this->user()->id);

        return $id !== null ? $this->asJson($this->state($imports->get($id))) : $this->asFailure(Craft::t('quick-seo', 'An import is already running.'));
    }

    public function actionStop(): Response
    {
        $this->requirePostRequest();
        $this->requireAcceptsJson();
        $imports = Plugin::getInstance()->getImports();
        $latest = $imports->latest($this->kind(), $this->owner());
        if ($latest !== null) {
            $imports->stop($latest['id']);
        }

        return $this->asJson($this->state($latest !== null ? $imports->get($latest['id']) : null));
    }

    /**
     * @param array<mixed> $data
     */
    private function check(string $kind, bool $isReplacing, array $data = []): Response
    {
        $imports = Plugin::getInstance()->getImports();
        $id = $imports->start($kind, true, $isReplacing, $data, $this->user()->id);

        return $id !== null ? $this->asJson($this->state($imports->get($id))) : $this->asFailure(Craft::t('quick-seo', 'An import is already running.'));
    }

    /**
     * That a run is over, for people who hear the screen.
     *
     * @param Run|null $run
     */
    private function ending(?array $run): string
    {
        $name = $run !== null ? Plugin::getInstance()->getImports()->importer($run['kind'])::label() : '';

        return match ($run['state'] ?? null) {
            Imports::DONE => Craft::t('quick-seo', '{name}: finished.', ['name' => $name]),
            Imports::STOPPED => Craft::t('quick-seo', '{name}: stopped.', ['name' => $name]),
            Imports::FAILED => Craft::t('quick-seo', '{name}: stopped at an error.', ['name' => $name]),
            default => '',
        };
    }

    /**
     * What a screen needs to show a run.
     *
     * @param Run|null $run
     * @return array{isRunning: bool, done: float, total: int, text: string, html: string}
     */
    private function state(?array $run): array
    {
        $isRunning = $run !== null && $run['state'] === Imports::RUNNING;
        $imports = Plugin::getInstance()->getImports();

        return ['isRunning' => $isRunning] + ($isRunning ? $imports->progress($run) : ['done' => 0, 'total' => 1, 'text' => $this->ending($run)]) + [
            'html' => $run !== null && !$isRunning ? Compat::view()->renderTemplate('quick-seo/_import/_result', ['run' => $run, 'parts' => $imports->importer($run['kind'])::parts()]) : '',
        ];
    }
}
