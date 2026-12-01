<?php

namespace Aldanux\StatamicPolls\Tags;

use Aldanux\StatamicPolls\Enums\Audience;
use Aldanux\StatamicPolls\Enums\ClosedDisplay;
use Aldanux\StatamicPolls\Enums\PollStatus;
use Aldanux\StatamicPolls\Enums\VoteOutcome;
use Aldanux\StatamicPolls\Options\PollOption;
use Aldanux\StatamicPolls\Poll;
use Aldanux\StatamicPolls\PollManager;
use Aldanux\StatamicPolls\VoteProtection;
use Carbon\CarbonImmutable;
use Statamic\Contracts\Query\Builder;
use Statamic\Entries\Entry as StatamicEntry;
use Statamic\Facades\Site;
use Statamic\Tags\Tags;

/**
 * {{ polls :poll="poll" }}                  renders a poll (or, as a pair, exposes its data)
 * {{ polls:archive group="player-of-month" }} every opened poll of a group, newest first
 * {{ polls:winner group="player-of-month" }}  the winning answer(s) of the latest closed poll
 * {{ polls:head }}                          tiny pre-paint script for the <head> (see head())
 * {{ polls:outcome :poll="id" }}             the result of a vote sent without JavaScript
 *
 * The markup is cache-safe: nothing in it depends on the visitor. Their state (voted, login)
 * is fetched by polls.js from the state endpoint.
 */
class Polls extends Tags
{
    protected static $handle = 'polls';

    public function index(): string|array
    {
        $poll = $this->pollFromParams();

        if (! $poll || ! $poll->isPublished()) {
            return $this->isPair ? [] : '';
        }

        $data = $this->pollData($poll);

        return $this->isPair ? $data : view('statamic-polls::poll', $data)->render();
    }

    public function archive(): string|array
    {
        $polls = $this->manager()
            ->inGroup($this->params->get('group'), $this->site())
            ->map(fn (Poll $poll): array => $this->pollData($poll))
            ->values()
            ->all();

        $data = ['items' => $polls, 'total_items' => count($polls), 'no_results' => $polls === []];

        return $this->isPair ? $data : view('statamic-polls::archive', $data)->render();
    }

    /**
     * A tiny inline script for the <head>. Pages are cached, so the markup always shows the
     * voting form; polls.js only learns "already voted" after loading, which made the form
     * flash before the thanks message. This reads the browser's own record of its votes
     * (localStorage, written by polls.js) and adds CSS that swaps form for thanks before the
     * first paint. The server stays the authority: polls.js corrects it if it was wrong.
     */
    public function head(): string
    {
        return <<<'HTML'
            <script>(function(){try{var p='statamic-polls:voted:',c='';for(var i=0;i<localStorage.length;i++){var k=localStorage.key(i);if(k&&k.indexOf(p)===0){var id=k.slice(p.length).replace(/[^A-Za-z0-9_-]/g,'');var s='[data-poll="'+id+'"] ';c+=s+'[data-poll-form]{display:none!important}'+s+'[data-poll-thanks]{display:block!important}';}}if(c){var e=document.createElement('style');e.setAttribute('data-polls-voted','');e.textContent=c;document.head.appendChild(e);}}catch(e){}})();</script>
            HTML;
    }

    /**
     * The result of a vote sent without JavaScript: the form posts, and the visitor comes back
     * with the outcome flashed to the session. It depends on the visitor, so wrap it in
     * {{ nocache }} on cached pages. Without a match it renders nothing (a pair given an empty
     * array would still render its content).
     *
     * @return array{outcome: string, message: string, is_success: bool}|string
     */
    public function outcome(): array|string
    {
        $outcome = VoteOutcome::tryFrom((string) session('statamic-polls.outcome'));

        if (! $outcome) {
            return '';
        }

        $limitedToPoll = $this->params->has('poll') || $this->params->has('id') || $this->params->has('from');

        if ($limitedToPoll && session('statamic-polls.poll') !== $this->pollFromParams()?->id()) {
            return '';
        }

        return [
            'outcome' => $outcome->value,
            'message' => __('statamic-polls::messages.'.$outcome->value, [], $this->locale($this->site())),
            'is_success' => $outcome->counts() || $outcome === VoteOutcome::AlreadyVoted,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function winner(): array
    {
        $poll = $this->manager()
            ->inGroup($this->params->get('group'), $this->site())
            ->first(fn (Poll $poll): bool => $poll->status() === PollStatus::Closed && $poll->frozenResults() !== null);

        if (! $poll) {
            return [];
        }

        $data = $this->pollData($poll);

        return ['poll' => $data, 'winners' => $data['winners'], 'winner' => $data['winner']];
    }

    /**
     * @return array<string, mixed>
     */
    protected function pollData(Poll $poll): array
    {
        $manager = $this->manager();
        $status = $poll->status();
        $site = $poll->site();
        $options = $poll->options();
        $results = null;
        $winners = [];
        $isClosed = $status === PollStatus::Closed;
        $showsResults = $isClosed && $poll->closedDisplay() === ClosedDisplay::Results;

        // Only final results go in the markup: live counts would be frozen in the static cache.
        if ($isClosed) {
            $tally = $manager->results($poll);
            $optionsByKey = $options->keyBy(fn (PollOption $option): string => $option->key);

            // Winner-only polls keep the counts out of the markup altogether, not just hidden.
            $winners = collect($tally->winners())
                ->map(fn (string $key): array => [...$optionsByKey[$key]->toTemplateData($site), 'is_winner' => true])
                ->all();

            if ($showsResults) {
                $results = collect($tally->options())
                    ->map(fn (array $result): array => [
                        ...$optionsByKey[$result['key']]->toTemplateData($site),
                        ...$result,
                        'votes_text' => trans_choice('statamic-polls::messages.votes', $result['votes'], [], $this->locale($site)),
                    ])
                    ->all();

                // With the ranking public, the winners keep their counts too ({{ winner:percent }}).
                $winners = array_values(array_filter($results, fn (array $result): bool => $result['is_winner']));
            }
        }

        // Augmenting an empty assets field still asks for its container, so only when set.
        $winnerImage = $isClosed && ! $showsResults && filled($poll->entry()->value('winner_image'))
            ? $poll->entry()->augmentedValue('winner_image')->value()
            : null;
        $winnerImageAlt = trim((string) $poll->entry()->value('winner_image_alt'));

        $opensAt = $this->displayDate($poll->opensAt());
        $closesAt = $this->displayDate($poll->closesAt());

        return [
            'id' => $poll->id(),
            'title' => $poll->title(),
            'question' => $poll->question(),
            'description' => $poll->entry()->value('description'),
            'group' => $poll->group(),
            'site' => $site,
            'status' => $status->value,
            'is_scheduled' => $status === PollStatus::Scheduled,
            'is_open' => $status === PollStatus::Open,
            'is_closed' => $isClosed,
            'closed_display' => $poll->closedDisplay()->value,
            'shows_results' => $showsResults,
            'shows_winner' => $isClosed && ! $showsResults,
            'opens_at' => $opensAt,
            'closes_at' => $closesAt,
            'opens_on_text' => $opensAt ? $this->sentence('opens_on', $opensAt, $site) : null,
            'closes_on_text' => $closesAt ? $this->sentence('closes_on', $closesAt, $site) : null,
            'login_required' => $poll->audience() === Audience::Authenticated,
            'results_visibility' => $poll->resultsVisibility()->value,
            'options' => $options->map(fn (PollOption $option): array => $option->toTemplateData($site))->all(),
            'results' => $results,
            'total_votes' => $results === null ? null : array_sum(array_column($results, 'votes')),
            'total_votes_text' => $results === null ? null : trans_choice('statamic-polls::messages.votes', array_sum(array_column($results, 'votes')), [], $this->locale($site)),
            'winners' => $winners,
            'winner' => $winners[0] ?? null,
            'winner_image' => $winnerImage,
            'winner_image_alt' => $winnerImageAlt !== '' ? $winnerImageAlt : ($winners === [] ? $poll->title() : __('statamic-polls::messages.winner_alt', ['name' => collect($winners)->pluck('label')->join(', ')], $this->locale($site))),
            'state_url' => route('statamic.statamic-polls.state', ['poll' => $poll->id(), 'site' => $site], false),
            'vote_url' => route('statamic.statamic-polls.vote', ['poll' => $poll->id()], false),
            'honeypot' => config('statamic-polls.protection.honeypot'),
            'shows_outcome_without_js' => $status === PollStatus::Open && ! $this->usesFullStaticCaching(),
            'turnstile_site_key' => app(VoteProtection::class)->turnstileEnabled() ? config('statamic-polls.turnstile.site_key') : null,
            'entry' => $poll->entry(),
        ];
    }

    /**
     * With the `full` strategy a vote without JavaScript can't work (the cached form carries
     * Statamic's CSRF placeholder), and a nocache region would cost a PHP request on every view.
     */
    protected function usesFullStaticCaching(): bool
    {
        $strategy = config('statamic.static_caching.strategy');

        return is_string($strategy) && config("statamic.static_caching.strategies.{$strategy}.driver") === 'file';
    }

    protected function pollFromParams(): ?Poll
    {
        $value = $this->params->get('poll') ?? $this->params->get('id') ?? $this->params->get('from');

        // An entries field gives a query builder (or a collection) even with max_items: 1.
        if ($value instanceof Builder && method_exists($value, 'first')) {
            $value = $value->first();
        }

        if (is_iterable($value)) {
            $value = collect($value)->first();
        }

        if ($value instanceof StatamicEntry) {
            return $this->manager()->find((string) $value->id(), $this->site());
        }

        return is_string($value) && $value !== '' ? $this->manager()->find($value, $this->site()) : null;
    }

    protected function displayDate(?CarbonImmutable $date): ?CarbonImmutable
    {
        $timezone = config('statamic.system.display_timezone') ?: config('app.timezone');

        return $date?->setTimezone($timezone);
    }

    protected function sentence(string $key, CarbonImmutable $date, string $site): string
    {
        $locale = $this->locale($site);

        return __('statamic-polls::messages.'.$key, ['date' => $date->locale($locale)->isoFormat('LLL')], $locale);
    }

    protected function locale(string $site): string
    {
        return Site::get($site)?->lang() ?? app()->getLocale();
    }

    protected function site(): string
    {
        $site = $this->params->get('site') ?? $this->context->get('site');

        if ($site instanceof \Statamic\Sites\Site) {
            return $site->handle();
        }

        return is_string($site) && Site::get($site) ? $site : Site::current()->handle();
    }

    protected function manager(): PollManager
    {
        return app(PollManager::class);
    }
}
