<?php

namespace App\Mail;

use App\Services\Alerts\AlertText;

/**
 * What changed since the last alert: problems that are new, problems that
 * are over (App\Services\Alerts\AlertCenter).
 */
final class AlertMail extends ServerMail
{
    /**
     * @param  list<array{kind: string, data: array<string, mixed>}>  $problems
     * @param  list<array{kind: string, data: array<string, mixed>}>  $solved
     */
    public function __construct(
        private readonly array $problems,
        private readonly array $solved,
    ) {}

    protected function compose(): array
    {
        $blocks = [];

        foreach ($this->problems as $problem) {
            $blocks[] = ['tone' => 'problem'] + AlertText::problem($problem['kind'], $problem['data']);
        }

        foreach ($this->solved as $problem) {
            $blocks[] = ['tone' => 'solved', 'heading' => AlertText::solved($problem['kind'], $problem['data'])];
        }

        $first = $blocks[0]['heading'];
        $count = count($this->problems) ?: count($this->solved);
        $solvedOnly = $this->problems === [];

        // One thing: its own words. Several: how many, then the list.
        $title = match (true) {
            count($blocks) === 1 => $first,
            $solvedOnly => trans_choice('alerts.title_solved', $count, ['count' => $count]),
            default => trans_choice('alerts.title_problems', $count, ['count' => $count]),
        };

        // "Solved:" before the one thing; "2 problems are over" says it itself.
        $prefix = $solvedOnly && count($blocks) === 1 ? __('alerts.subject_solved') : __('alerts.subject_problem');

        if (count($blocks) === 1) {
            unset($blocks[0]['heading']);
        }

        $page = AlertText::page(($this->problems[0] ?? $this->solved[0])['kind']);

        return [
            'subject' => $prefix.' '.$title,
            'title' => $title,
            'blocks' => $blocks,
            'action' => ['label' => __("alerts.open.{$page}"), 'url' => self::address("/settings/{$page}")],
            'notes' => array_values(array_filter([
                $solvedOnly ? null : __('alerts.note_once'),
                __('alerts.note_settings', ['address' => self::address()]),
            ])),
        ];
    }
}
