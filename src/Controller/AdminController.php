<?php

declare(strict_types=1);

namespace XDep\AiBundle\Controller;

use Doctrine\DBAL\Exception as DbalException;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\AbstractQuery;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\Flash\FlashBagInterface;
use Symfony\Component\HttpFoundation\Session\FlashBagAwareSessionInterface;
use XDep\AiBundle\Admin\BudgetReport;
use XDep\AiBundle\Admin\JournalFilter;
use XDep\AiBundle\Admin\SkillVersionHistory;
use XDep\AiBundle\Admin\SpendChart;
use XDep\AiBundle\Entity\CallRecord;
use XDep\AiBundle\Entity\ChangeRecord;
use XDep\AiBundle\Entity\SwitchState;
use XDep\AiBundle\Gateway\AiTunnelAccount;
use XDep\AiBundle\Gateway\Call;
use XDep\AiBundle\Gateway\ModelCatalog;
use XDep\AiBundle\Grounding\AnswerRules;
use XDep\AiBundle\Guard\BudgetAlert;
use XDep\AiBundle\Guard\BudgetConflict;
use XDep\AiBundle\Guard\BudgetSettings;
use XDep\AiBundle\Guard\BudgetStore;
use XDep\AiBundle\Guard\Limits;
use XDep\AiBundle\Guard\Period;
use XDep\AiBundle\Guard\Protection;
use XDep\AiBundle\Guard\Violations;
use XDep\AiBundle\Journal\CallJournal;
use XDep\AiBundle\Journal\CostReconciler;
use XDep\AiBundle\Skill\InvalidSkillSetting;
use XDep\AiBundle\Skill\SkillRegistry;
use XDep\AiBundle\Skill\SkillSettingsConflict;
use XDep\AiBundle\Skill\SkillSettingsStore;
use XDep\AiBundle\State\AiSwitch;
use XDep\AiBundle\Tool\Toolbox;

/**
 * Страницы настроек ИИ. Модуль несёт их сам; проект только даёт на них ссылку из своего меню.
 *
 * Каждая страница закрыта отдельным правом. Всё, что меняет состояние, принимается только
 * отправкой формы, с причиной, и записывается вместе с именем того, кто это сделал.
 *
 * @phpstan-type BudgetRow array{period: string, title: string, spent: int|null, reserved: int|null, limit: int|null, remaining: int|null, percent: int|null, state: string, until: \DateTimeImmutable}
 * @phpstan-type BudgetGuests array{spent: int|null, reserved: int|null, limit: int|null, remaining: int|null, percent: int|null, state: string}
 * @phpstan-type BudgetView array{settings: BudgetSettings|null, is_set: bool, usage_known: bool, rows: list<BudgetRow>, guests: BudgetGuests, stopped: list<string>, stopped_until: \DateTimeImmutable|null, skill: string|null}
 */
final class AdminController extends AbstractController
{
    private const string CSRF = 'xdep_ai_admin';
    private const string PROVIDER_CHECK = 'xdep_ai_latest_provider_check';
    private const string RECONCILE_AFTER = 'xdep_ai_reconcile_after';
    private const int CHANGES_PAGE = 10;
    private const int JOURNAL_PAGE = 200;
    private const int VIOLATIONS_PAGE = 25;
    private const array JOURNAL_OUTCOMES = [JournalFilter::ATTEMPTED, CallRecord::OK, CallRecord::REFUSED, CallRecord::FAILED, CallRecord::CANCELLED, CallRecord::STARTED];

    public function __construct(
        private readonly AiSwitch $switch,
        private readonly SkillRegistry $skills,
        private readonly SkillSettingsStore $settings,
        private readonly ModelCatalog $models,
        private readonly CallJournal $journal,
        private readonly AiTunnelAccount $account,
        private readonly CostReconciler $reconciler,
        private readonly EntityManagerInterface $em,
        private readonly ClockInterface $clock,
        private readonly Toolbox $toolbox,
        private readonly BudgetStore $budgets,
        private readonly Violations $violations,
        private readonly BudgetReport $report,
        private readonly SkillVersionHistory $versionHistory,
        private readonly string $adminRole,
        /** @var array{model: string|null, enforce: bool, wait_ms: int, attack_from: float, off_topic_from: float, abuse_from?: float|null} */
        private readonly array $classifier = ['model' => null, 'enforce' => false, 'wait_ms' => 1500, 'attack_from' => 0.9, 'off_topic_from' => 0.9],
        private readonly ?LoggerInterface $logger = null,
        private readonly ?string $panelUrl = null,
    ) {
    }

    public function overview(Request $request): Response
    {
        $this->denyAccessUnlessGranted($this->adminRole);
        $skills = $this->skills->all();
        $periods = $this->periods();
        $spend = $this->read('все списания', fn (): array => $this->spend(null, $periods));
        $spendBySkill = $this->read('списания по навыкам', fn (): array => $this->spendBy('skill', $periods));
        $archivedSpend = [];
        foreach (array_diff_key($spendBySkill ?? [], $skills) as $retiredSkillPeriods) {
            foreach ($retiredSkillPeriods as $period => $totals) {
                foreach ($totals as $metric => $value) {
                    $archivedSpend[$period][$metric] = ($archivedSpend[$period][$metric] ?? 0) + $value;
                }
            }
        }
        $rawChangePage = $request->query->all()['changes'] ?? null;
        $openHistory = \is_string($rawChangePage) && 1 === preg_match('/^[1-9][0-9]{0,4}$/D', $rawChangePage);
        $changePage = $openHistory ? (int) $rawChangePage : 1;
        $rawChangeHead = $request->query->all()['changes_until'] ?? null;
        $changeHead = $openHistory && \is_string($rawChangeHead) && 1 === preg_match('/^[1-9][0-9]{0,9}$/D', $rawChangeHead) ? (int) $rawChangeHead : null;
        $pardonSubject = $openHistory ? JournalFilter::fromQuery(['subject' => $request->query->all()['pardon_subject'] ?? ''], [])->subject : '';
        $changeTool = $request->query->all()['change_tool'] ?? '';
        $changeTool = $openHistory && \is_string($changeTool) && 1 === preg_match('/\A[a-z][a-z0-9_]{0,63}\z/', $changeTool) ? $changeTool : '';
        $changes = $this->read('история изменений', function () use ($changeHead, $changePage, $pardonSubject, $changeTool): array {
            $query = $this->em->createQueryBuilder()->select('c')->from(ChangeRecord::class, 'c')
                ->orderBy('c.id', 'DESC')->setMaxResults(self::CHANGES_PAGE + 1)->setFirstResult(($changePage - 1) * self::CHANGES_PAGE);
            if (null !== $changeHead) {
                $query->andWhere('c.id <= :head')->setParameter('head', $changeHead);
            }
            if ('' !== $pardonSubject) {
                $query->andWhere('c.scope = :scope AND c.action = :action')->setParameter('scope', 'person:'.$pardonSubject)->setParameter('action', Violations::PARDON);
            } elseif ('' !== $changeTool) {
                $query->andWhere('c.scope = :scope')->setParameter('scope', Toolbox::scope($changeTool));
            }

            return $query->getQuery()->getResult();
        });
        $visibleChanges = null === $changes ? null : \array_slice($changes, 0, self::CHANGES_PAGE);
        $archivedSkillRefs = [];
        foreach ($visibleChanges ?? [] as $change) {
            if (str_starts_with($change->scope, 'skill:') && !isset($skills[substr($change->scope, 6)])) {
                $archivedSkillRefs[$change->scope] = substr(hash('sha256', $change->scope), 0, 8);
            }
        }

        return $this->render('@XDepAi/admin/overview.html.twig', [
            'skills' => $skills,
            'state' => $this->state(AiSwitch::AI),
            'skill_states' => array_map(fn ($skill) => $this->state(AiSwitch::skillScope($skill->key)), $skills),
            'skill_model_ready' => array_map(fn (string $model): bool => $this->models->allows($model, 'chat'), $this->settings->currentModels($skills)),
            'has_key' => $this->account->hasKey(),
            'panel_url' => $this->panelUrl,
            'provider_check' => $this->latestProviderCheck($request),
            'models' => $this->models->all(),
            'spend' => $spend,
            'spend_by_skill' => null === $spendBySkill ? null : array_intersect_key($spendBySkill, $skills),
            'archived_skill_spend' => $archivedSpend,
            'spend_by_model' => $this->read('списания по моделям', fn (): array => $this->spendBy('model', $periods)),
            'awaiting_cost' => $this->read('очередь сверки', fn (): int => $this->journal->awaitingCostCount()),
            'reconcile_continues' => $request->hasSession() && $request->getSession()->has(self::RECONCILE_AFTER),
            'reconcile_batch_size' => CostReconciler::BATCH_SIZE,
            'budget' => $budget = $this->budget(),
            'budget_focus' => $this->budgetFocus($request),
            'budget_revision' => BudgetStore::revision($budget['settings']),
            'skill_budgets' => $this->skillBudgets($budget),
            'budget_report' => $this->budgetReport($budget, $periods),
            'classifier' => $this->classifier,
            'verdicts' => $this->read('вердикты классификатора', fn (): array => $this->journal->verdictCounts($periods['week'], $periods['today']->modify('+1 day'))),
            'over_reserve' => $this->read('превышения резерва', fn (): int => $this->journal->overReserveCount($this->clock->now()->modify('-30 days'))),
            'changes' => $visibleChanges,
            'archived_skill_refs' => $archivedSkillRefs,
            'change_page' => $changePage,
            'change_head' => $changeHead ?? (1 === $changePage ? ($changes[0]->id ?? null) : null),
            'pardon_subject' => $pardonSubject,
            'change_tool' => $changeTool,
            'has_older_changes' => \count($changes ?? []) > self::CHANGES_PAGE,
            'open_history' => $openHistory,
        ]);
    }

    public function flip(Request $request): Response
    {
        $this->guard($request);
        $scope = $request->request->getString('scope');
        $skill = str_starts_with($scope, 'skill:') ? substr($scope, 6) : null;
        $tool = str_starts_with($scope, 'tool:') ? substr($scope, 5) : null;
        if (null !== $tool) {
            // Выключатель инструмента один на все навыки; вернуться надо на страницу того навыка, с которой его нажали.
            $skill = $request->request->getString('back');
            if (!$this->toolbox->has($tool) || !$this->skills->has($skill) || !\in_array($tool, $this->skills->get($skill)->tools, true)) {
                throw $this->createNotFoundException();
            }
        } elseif (AiSwitch::AI !== $scope && (null === $skill || !$this->skills->has($skill))) {
            throw $this->createNotFoundException();
        }

        $enabled = $request->request->getBoolean('enabled');
        $reason = $request->request->getString('reason');
        $error = null;
        $invalid = false;
        $changed = false;
        try {
            $changed = $this->switch->setIfChanged($scope, $enabled, $reason, $this->author());
        } catch (\InvalidArgumentException $e) {
            $error = $e->getMessage();
            $invalid = true;
        } catch (DbalException $e) {
            if (null === $tool) {
                throw $e;
            }
            $this->logReadFailure('переключение инструмента', $e);
            $error = 'Не удалось подтвердить сохранение. Проверьте текущее состояние и повторите попытку.';
        }

        if (null === $tool) {
            $global = AiSwitch::AI === $scope;
            $flashKey = $global ? 'xdep_ai_global_switch' : 'xdep_ai_skill_switch_'.$skill;
            self::flashes($request)->set($flashKey, [[
                'error' => $error,
                'reason' => null === $error ? '' : self::draftValue($reason, 500),
                'enabled' => $enabled,
                'changed' => $changed,
            ]]);

            return $global
                ? $this->redirectToRoute('xdep_ai_admin_overview', ['_fragment' => 'ai-switch-feedback'])
                : $this->redirectToRoute('xdep_ai_admin_skill', ['key' => $skill, '_fragment' => 'skill-switch-feedback']);
        }

        $ticket = bin2hex(random_bytes(12));
        self::flashes($request)->set(self::toolSwitchFlash($skill, $ticket), [[
            'tool' => $tool, 'error' => $error, 'invalid' => $invalid, 'enabled' => $enabled, 'changed' => $changed,
            'reason' => null === $error ? '' : self::draftValue($reason, 500),
        ]]);

        return $this->redirectToRoute('xdep_ai_admin_skill', ['key' => $skill, 'tool_result' => $ticket, '_fragment' => 'tool-'.$tool.'-feedback']);
    }

    public function check(Request $request): Response
    {
        $this->guard($request);
        $session = $request->getSession();
        $session->set(self::PROVIDER_CHECK, [
            'context' => $this->account->checkContext(),
            'result' => $this->account->check() + ['checked_at' => $this->clock->now()->format(\DATE_ATOM)],
        ]);
        self::flashes($request)->set('xdep_ai_check', [true]);

        return $this->redirectToRoute('xdep_ai_admin_overview', ['_fragment' => 'provider-check-result']);
    }

    /** @return array<string, mixed>|null */
    private function latestProviderCheck(Request $request): ?array
    {
        $context = $this->account->checkContext();
        if (null === $context || !$request->hasSession()) {
            return null;
        }
        $last = $request->getSession()->get(self::PROVIDER_CHECK);

        return $context === ($last['context'] ?? null) ? $last['result'] : null;
    }

    public function reconcile(Request $request): Response
    {
        $this->guard($request);
        $session = $request->getSession();
        $result = $this->reconciler->runBatch((int) $session->get(self::RECONCILE_AFTER, 0));
        if (null === $result['next']) {
            $session->remove(self::RECONCILE_AFTER);
        } else {
            $session->set(self::RECONCILE_AFTER, $result['next']);
        }
        self::flashes($request)->set('xdep_ai_budget_reconcile', [$result]);

        return $this->redirectToRoute('xdep_ai_admin_overview', ['_fragment' => 'budget-reconcile-result']);
    }

    public function saveBudget(Request $request): Response
    {
        $this->guard($request);
        $limits = $request->request->all('limits');
        $guestsDay = $request->request->get('guests_day');
        $warnPercent = $request->request->get('warn_percent');
        $shares = array_intersect_key($request->request->all('shares'), $this->skills->all());
        $reason = $request->request->getString('reason');
        $revision = $request->request->getString('revision');
        $focus = $this->budgetFocus($request);
        $return = null === $focus ? [] : ['edit_share' => $focus];

        try {
            $this->budgets->save($limits, $guestsDay, $warnPercent, $shares, $reason, $this->author(), $revision);
            self::flashes($request)->get('xdep_ai_budget_draft');
            self::flashes($request)->set('xdep_ai_budget_saved', [true]);
        } catch (BudgetConflict|\InvalidArgumentException|DbalException $e) {
            $draft = [
                'error' => $e->getMessage(), 'reason' => self::draftValue($reason, 400),
            ];
            if (!$e instanceof BudgetConflict) {
                $draft += [
                    'revision' => substr($revision, 0, 64),
                    'limits' => self::draftFields($limits, Period::ALL),
                    'guests_day' => self::draftValue($guestsDay),
                    'warn_percent' => self::draftValue($warnPercent),
                    'shares' => self::draftFields($shares, array_keys($this->skills->all())),
                ];
            }
            if ($e instanceof DbalException) {
                $this->logger?->error('Не удалось подтвердить сохранение бюджета ИИ.', ['class' => $e::class]);
                $draft['error'] = 'Не удалось подтвердить сохранение бюджета. Проверьте действующие пределы и при необходимости повторите изменение.';
            }
            self::flashes($request)->set('xdep_ai_budget_draft', [$draft]);

            return $this->redirectToRoute('xdep_ai_admin_overview', $return + ['_fragment' => 'budget-validation-error']);
        }

        return $this->redirectToRoute('xdep_ai_admin_overview', $return + ['_fragment' => 'budget-save-result']);
    }

    public function skill(Request $request, string $key): Response
    {
        $this->denyAccessUnlessGranted($this->adminRole);
        $skill = $this->skillOr404($key);
        $periods = $this->periods();
        $spend = $this->read('списания навыка', fn (): array => $this->spend($key, $periods));
        $awaitingCost = ($spend['month']['pending'] ?? 0) > 0
            ? $this->read('очередь сверки навыка', fn (): int => $this->journal->awaitingCostCount($key, $periods['month'], $periods['today']->modify('+1 day')))
            : 0;
        $now = $this->clock->now();
        $budgetSource = $this->read('настройки бюджета для навыка', fn (): array => ['settings' => $this->budgets->current()]);
        $budgetSettings = $budgetSource['settings'] ?? null;
        $occupied = $budgetSettings?->isSet() ? $this->readBudgetUsage($now, $key, isset($budgetSettings->shares[$key])) : null;
        $current = $this->settings->current($skill);
        $ticket = $request->query->all()['settings_result'] ?? null;
        $feedback = $request->hasSession() && \is_string($ticket) && 1 === preg_match('/^[a-f0-9]{24}$/D', $ticket)
            ? (self::flashes($request)->get(self::skillSettingsFlash($key, $ticket))[0] ?? null)
            : null;
        $tools = $this->toolbox->of($skill);
        $withTools = [] !== $this->toolbox->offered($skill, $tools);
        $skills = $this->skills->all();
        $toolTicket = $request->query->all()['tool_result'] ?? null;
        $toolFeedback = $request->hasSession() && \is_string($toolTicket) && 1 === preg_match('/\A[a-f0-9]{24}\z/', $toolTicket)
            ? (self::flashes($request)->get(self::toolSwitchFlash($key, $toolTicket))[0] ?? null)
            : null;

        return $this->render('@XDepAi/admin/skill.html.twig', [
            'skills' => $skills,
            'skill' => $skill,
            'state' => $this->state(AiSwitch::skillScope($key)),
            'ai_state' => $this->state(AiSwitch::AI),
            'has_key' => $this->account->hasKey(),
            'panel_url' => $this->panelUrl,
            'provider_check' => $this->latestProviderCheck($request),
            'budget_settings_known' => null !== $budgetSource,
            'global_budget' => $this->budgetView($now, $budgetSettings, $occupied),
            'current' => $current,
            'settings_revision' => SkillSettingsStore::revision($current),
            'settings_feedback' => $feedback,
            'chat_models' => $this->models->forRole('chat'),
            'model_catalogue' => $this->models->all(),
            'max_tokens_limit' => SkillSettingsStore::MAX_TOKENS_LIMIT,
            'prompt_limit' => SkillSettingsStore::PROMPT_LIMIT,
            'spend' => $spend,
            'spend_awaiting_cost' => $awaitingCost,
            'spend_query' => [
                'skill' => $key, 'from' => $periods['month']->format('Y-m-d'), 'to' => $periods['today']->format('Y-m-d'),
                'outcome' => JournalFilter::ATTEMPTED,
            ],
            'limit_titles' => Limits::TITLES,
            'limit_max' => Limits::MAX,
            'protection_titles' => Protection::TITLES,
            'protection_actions' => array_replace(Protection::ACTIONS, [
                Protection::BAN => 'Отказать и учесть нарушение', Protection::OPERATOR => 'Запросить передачу', Protection::ASK => 'Предложить связь',
            ]),
            'protection_ranges' => Protection::RANGE,
            'classifier' => $this->classifier + ['abuse_from' => null],
            'protection_checks' => $this->read('проверки сообщений навыка', fn (): array => $this->journal->verdictCounts($periods['week'], $periods['today']->modify('+1 day'), $key)),
            'protection_check_query' => ['skill' => $key, 'role' => 'classifier', 'caller' => JournalFilter::CALLER_USERS,
                'outcome' => JournalFilter::ATTEMPTED, 'from' => $periods['week']->format('Y-m-d'), 'to' => $periods['today']->format('Y-m-d')],
            'budget' => $this->budgetView($now, $budgetSettings, $occupied, $key),
            'version_history' => $this->skillVersionHistory($request, $key, $current->version),
            'answer_rules' => AnswerRules::rules($withTools),
            'answer_rules_with_tools' => $withTools,
            'tool_feedback' => $toolFeedback,
            'tools' => array_map(
                fn (array $tool, string $name): array => $tool + [
                    'name' => $name, 'state' => $this->state(Toolbox::scope($name)),
                    'skills' => array_filter($skills, static fn ($item): bool => \in_array($name, $item->tools, true)),
                ],
                $tools, array_keys($tools),
            ),
        ]);
    }

    public function saveSkill(Request $request, string $key): Response
    {
        $this->guard($request);
        $skill = $this->skillOr404($key);
        $prompt = $request->request->getString('prompt');
        $model = $request->request->getString('model');
        $maxTokens = $request->request->getString('max_tokens');
        $reason = $request->request->getString('reason');
        $limits = $request->request->all('limits');
        $protection = $request->request->all('protection');
        $revision = $request->request->getString('revision');
        $tokens = is_numeric($maxTokens) ? (float) $maxTokens : 0.0;
        $tokenLimit = $tokens >= 1 && $tokens <= SkillSettingsStore::MAX_TOKENS_LIMIT && floor($tokens) === $tokens ? (int) $tokens : 0;
        $ticket = bin2hex(random_bytes(12));

        try {
            if (1 !== preg_match('/^[a-f0-9]{64}$/D', $revision)) {
                throw new SkillSettingsConflict('Форма открыта до обновления. В форме показана действующая версия.');
            }
            $saved = $this->settings->save(
                $skill,
                $prompt,
                $model,
                $tokenLimit,
                $reason,
                $this->author(),
                $limits,
                $protection,
                $revision,
            );
            $result = ['version' => $saved->version];
            $fragment = 'skill-settings-saved';
        } catch (SkillSettingsConflict|\InvalidArgumentException|DbalException $e) {
            $error = $e->getMessage();
            if ($e instanceof DbalException) {
                $this->logger?->error('Не удалось подтвердить сохранение настроек навыка.', ['class' => $e::class]);
                $error = 'Не удалось подтвердить сохранение настроек. Проверьте действующую версию и повторите попытку.';
            }
            $result = [
                'error' => $error,
                'field' => $e instanceof InvalidSkillSetting ? $e->field : null,
                'conflict' => $e instanceof SkillSettingsConflict,
                'revision' => substr($revision, 0, 64),
                'prompt' => $prompt,
                'model' => self::draftValue($model, 128),
                'max_tokens' => self::draftValue($maxTokens),
                'limits' => self::draftFields($limits, array_keys(Limits::TITLES)),
                'protection' => self::draftFields($protection, array_keys(Protection::TITLES)),
                'reason' => self::draftValue($reason, 400),
            ];
            $fragment = 'skill-settings-error';
        }
        self::flashes($request)->set(self::skillSettingsFlash($key, $ticket), [$result]);

        return $this->redirectToRoute('xdep_ai_admin_skill', ['key' => $key, 'settings_result' => $ticket, '_fragment' => $fragment]);
    }

    public function violations(Request $request): Response
    {
        $this->denyAccessUnlessGranted($this->adminRole);
        [$status, $filter] = $this->violationFilters($request);
        $now = $this->clock->now();
        $offset = ($filter->page - 1) * self::VIOLATIONS_PAGE;
        $offenders = $this->read('защитные метки и блокировки', fn (): array => 'active' === $status
            ? $this->violations->activeBlocks($now, self::VIOLATIONS_PAGE + 1, $offset, $filter->skill, $filter->caller, $filter->subject)
            : $this->violations->offenders(self::VIOLATIONS_PAGE + 1, $offset, $filter->skill, $filter->caller, $filter->subject, $now));

        return $this->render('@XDepAi/admin/violations.html.twig', [
            'skills' => $this->skills->all(),
            'status' => $status,
            'filter' => $filter,
            'offenders' => null === $offenders ? null : \array_slice($offenders, 0, self::VIOLATIONS_PAGE),
            'more' => \count($offenders ?? []) > self::VIOLATIONS_PAGE && $filter->page < JournalFilter::MAX_PAGE,
            'pardon_result' => $request->hasSession() ? (self::flashes($request)->get('xdep_ai_pardon')[0] ?? null) : null,
        ]);
    }

    public function pardon(Request $request): Response
    {
        $this->guard($request);
        [$status, $filter] = $this->violationFilters($request);
        $subject = $request->request->getString('subject');
        $reason = $request->request->getString('reason');
        $skill = $request->request->getString('back_skill');

        try {
            $this->violations->pardon($subject, $this->author(), $reason);
            $result = ['success' => true, 'message' => 'Счётчик меток сброшен во всех навыках. Причина сохранена в истории изменений.'];
        } catch (\InvalidArgumentException $e) {
            $result = ['success' => false, 'message' => $e->getMessage(), 'invalid' => true];
        } catch (DbalException $e) {
            $this->logReadFailure('сброс счётчика меток', $e);
            $result = ['success' => false, 'message' => 'Не удалось подтвердить сброс. Проверьте историю изменений и повторите попытку.'];
        }
        self::flashes($request)->set('xdep_ai_pardon', [$result + [
            'subject' => mb_substr($subject, 0, 64), 'skill' => mb_substr($skill, 0, 64), 'reason' => self::draftValue($reason, 400),
        ]]);

        $returnQuery = 'history' === $status ? ['status' => $status] : [];

        return $this->redirectToRoute('xdep_ai_admin_violations', $filter->toQuery() + $returnQuery + ['_fragment' => 'pardon-feedback']);
    }

    /** @return array{string, JournalFilter} */
    private function violationFilters(Request $request): array
    {
        $query = $request->query->all();
        $values = array_intersect_key($query, array_flip(['skill', 'caller', 'subject', 'page']));
        if (!\in_array($values['caller'] ?? '', ['', Call::PERSON, Call::GUEST], true)) {
            $values['caller'] = 'invalid';
        }

        return ['history' === ($query['status'] ?? null) ? 'history' : 'active', JournalFilter::fromQuery($values, [])];
    }

    public function journal(Request $request): Response
    {
        $this->denyAccessUnlessGranted($this->adminRole);
        $filter = JournalFilter::fromQuery($request->query->all(), self::JOURNAL_OUTCOMES);

        $query = $this->em->createQueryBuilder()->select('c')->from(CallRecord::class, 'c')->orderBy('c.id', 'DESC')
            ->setFirstResult(($filter->page - 1) * self::JOURNAL_PAGE)
            // Одна лишняя строка — чтобы знать, есть ли следующая страница, не считая весь журнал.
            ->setMaxResults(self::JOURNAL_PAGE + 1);
        if (null !== $filter->throughId) {
            $query->andWhere('c.id <= :through')->setParameter('through', $filter->throughId, Types::BIGINT);
        }
        if ('' !== $filter->skill) {
            $query->andWhere('c.skill = :skill')->setParameter('skill', $filter->skill);
        }
        if (JournalFilter::ATTEMPTED === $filter->outcome) {
            $query->andWhere('c.outcome <> :refused')->setParameter('refused', CallRecord::REFUSED);
        } elseif ('' !== $filter->outcome) {
            $query->andWhere('c.outcome = :outcome')->setParameter('outcome', $filter->outcome);
        }
        if ('' !== $filter->subject) {
            $query->andWhere('c.subject = :subject')->setParameter('subject', $filter->subject);
        }
        if (JournalFilter::CALLER_USERS === $filter->caller) {
            $query->andWhere('c.caller IN (:callers)')->setParameter('callers', [Call::PERSON, Call::GUEST]);
        } elseif ('' !== $filter->caller) {
            $query->andWhere('c.caller = :caller')->setParameter('caller', $filter->caller);
        }
        if ('' !== $filter->model) {
            $query->andWhere('c.model = :model')->setParameter('model', $filter->model);
        }
        if ('' !== $filter->role) {
            $query->andWhere('c.role = :role')->setParameter('role', $filter->role);
        }
        if (null !== $filter->settingsVersion) {
            $query->andWhere('c.settingsVersion = :version')->setParameter('version', $filter->settingsVersion, Types::INTEGER);
        }
        if ('open' === $filter->billing) {
            $query->andWhere('c.outcome = :open')->setParameter('open', CallRecord::STARTED);
        } elseif ('' !== $filter->billing) {
            $query->andWhere('c.costPending = :pending AND c.outcome NOT IN (:excluded)')
                ->setParameter('pending', 'pending' === $filter->billing, Types::BOOLEAN)
                ->setParameter('excluded', [CallRecord::STARTED, CallRecord::REFUSED]);
        }
        if ('' !== $filter->reason) {
            $reason = 'unknown' === $filter->reason ? '(c.reason = :reason OR c.reason IS NULL)' : 'c.reason = :reason';
            $query->andWhere($reason)->setParameter('reason', $filter->reason);
        }
        if (null !== $filter->from) {
            $query->andWhere('c.createdAt >= :from')->setParameter('from', $filter->from, Types::DATETIME_IMMUTABLE);
        }
        if (null !== $filter->to) {
            // «По дату» включает весь этот день.
            $query->andWhere('c.createdAt < :to')->setParameter('to', $filter->to->modify('+1 day'), Types::DATETIME_IMMUTABLE);
        }
        $failed = false;
        $calls = [];
        $hasCalls = true;
        try {
            $calls = $query->getQuery()->getResult();
            $hasCalls = [] !== $calls || $this->report->hasCalls();
        } catch (DbalException $e) {
            $failed = true;
            $this->logReadFailure('журнал вызовов', $e);
        }
        $more = \count($calls) > self::JOURNAL_PAGE;

        return $this->render('@XDepAi/admin/journal.html.twig', [
            'skills' => $this->skills->all(),
            'calls' => \array_slice($calls, 0, self::JOURNAL_PAGE),
            'filter' => $filter,
            'outcomes' => self::JOURNAL_OUTCOMES,
            'more' => $more && $filter->page < JournalFilter::MAX_PAGE,
            'failed' => $failed,
            'has_calls' => $hasCalls,
            'filtered' => [] !== $filter->toQuery(1, includeThrough: false),
            'through_id' => $filter->throughId ?? (1 === $filter->page ? ($calls[0]->id ?? null) : null),
            'billing_states' => JournalFilter::BILLING,
        ]);
    }

    public function turn(Request $request, string $turnId): Response
    {
        $this->denyAccessUnlessGranted($this->adminRole);
        $calls = $this->read('записи одного хода', fn (): array => $this->em->getRepository(CallRecord::class)->findBy(['turnId' => $turnId], ['id' => 'ASC']));
        if ([] === $calls) {
            throw $this->createNotFoundException('В журнале нет такого хода.');
        }

        $summary = ['attempts' => 0, 'refusals' => 0, 'open' => 0, 'pending' => 0, 'reserve' => 0, 'cost' => 0, 'duration' => 0];
        $scores = [];
        foreach ($calls ?? [] as $call) {
            if (CallRecord::REFUSED === $call->outcome) {
                ++$summary['refusals'];
                continue;
            }
            ++$summary['attempts'];
            $summary['cost'] += $call->costMicroRub;
            if (CallRecord::STARTED !== $call->outcome) {
                $summary['duration'] += $call->durationMs;
            }
            if (CallRecord::STARTED === $call->outcome || $call->costPending) {
                ++$summary[CallRecord::STARTED === $call->outcome ? 'open' : 'pending'];
                $summary['reserve'] += max(0, $call->reservedMicroRub - $call->costMicroRub);
            }
            $decoded = null === $call->scores ? null : json_decode($call->scores, true);
            if (\is_array($decoded)) {
                $scores[$call->id] = array_filter($decoded, static fn (mixed $value): bool => \is_string($value) || \is_int($value) || \is_float($value));
            }
        }

        return $this->render('@XDepAi/admin/turn.html.twig', [
            'skills' => $this->skills->all(),
            'turn_id' => $turnId,
            'calls' => $calls,
            'journal_query' => JournalFilter::fromQuery($request->query->all(), self::JOURNAL_OUTCOMES)->toQuery(),
            'summary' => $summary,
            'scores' => $scores,
        ]);
    }

    private function guard(Request $request): void
    {
        $this->denyAccessUnlessGranted($this->adminRole);
        if (!$this->isCsrfTokenValid(self::CSRF, $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException('Страница устарела: обновите её и повторите.');
        }
    }

    /** Флеш-сообщения сессии. Сессия Symfony их несёт; без них страницам настроек некуда положить итог действия. */
    private static function flashes(Request $request): FlashBagInterface
    {
        $session = $request->getSession();
        if (!$session instanceof FlashBagAwareSessionInterface) {
            throw new \LogicException('Страницам настроек ИИ нужна сессия с флеш-сообщениями.');
        }

        return $session->getFlashBag();
    }

    private static function draftValue(mixed $value, int $length = 64): string
    {
        return \is_scalar($value) ? mb_substr((string) $value, 0, $length) : '';
    }

    /**
     * @param array<string, mixed> $fields
     * @param list<string>         $keys
     *
     * @return array<string, string>
     */
    private static function draftFields(array $fields, array $keys): array
    {
        return array_map(
            static fn (mixed $value): string => self::draftValue($value),
            array_filter(array_intersect_key($fields, array_fill_keys($keys, true)), 'is_scalar'),
        );
    }

    private function author(): string
    {
        return $this->getUser()?->getUserIdentifier() ?? 'неизвестный';
    }

    private function skillOr404(string $key): \XDep\AiBundle\Skill\Skill
    {
        return $this->skills->has($key) ? $this->skills->get($key) : throw $this->createNotFoundException('Такого навыка нет.');
    }

    /**
     * @return array{enabled: bool, reason: string|null, by: string|null, at: \DateTimeImmutable|null}
     */
    private function state(string $scope): array
    {
        // AiSwitch пишет через DBAL. Читаем снимок из базы, минуя identity map ORM.
        $row = $this->em->createQueryBuilder()
            ->select('s')
            ->from(SwitchState::class, 's')
            ->where('s.scope = :scope')
            ->setParameter('scope', $scope)
            ->getQuery()
            ->getOneOrNullResult(AbstractQuery::HYDRATE_ARRAY);

        return ['enabled' => $row['enabled'] ?? true, 'reason' => $row['reason'] ?? null, 'by' => $row['changedBy'] ?? null, 'at' => $row['changedAt'] ?? null];
    }

    private function budgetFocus(Request $request): ?string
    {
        $key = $request->query->all()['edit_share'] ?? null;

        return \is_string($key) && $this->skills->has($key) ? $key : null;
    }

    private static function skillSettingsFlash(string $skill, string $ticket): string
    {
        return 'xdep_ai_skill_result_'.$skill.'_'.$ticket;
    }

    private static function toolSwitchFlash(string $skill, string $ticket): string
    {
        return 'xdep_ai_tool_result_'.$skill.'_'.$ticket;
    }

    /** @return array<string, mixed> */
    private function skillVersionHistory(Request $request, string $skill, int $current): array
    {
        $query = $request->query->all();
        $filter = JournalFilter::fromQuery(['page' => $query['versions_page'] ?? '', 'settings_version' => $query['version'] ?? ''], []);
        $head = JournalFilter::fromQuery(['settings_version' => $query['versions_through'] ?? ''], [])->settingsVersion;
        $through = min(max(1, $head ?? $current), $current);
        $rows = $this->read('версии настроек навыка', fn (): array => $this->versionHistory->list($skill, $filter->page, $through));
        $selected = $filter->settingsVersion;
        $detail = null !== $selected && $selected > 0
            ? $this->read('содержимое версии настроек навыка', fn (): array => ['entry' => $this->versionHistory->detail($skill, $selected)])
            : ['entry' => null];

        return [
            'page' => $filter->page, 'through' => $through, 'errors' => $filter->errors,
            'selected' => $selected, 'detail' => $detail,
            'more' => \count($rows ?? []) > SkillVersionHistory::PAGE_SIZE && $filter->page < JournalFilter::MAX_PAGE,
            'rows' => null === $rows ? null : \array_slice($rows, 0, SkillVersionHistory::PAGE_SIZE),
        ];
    }

    /**
     * @return array{settings: BudgetSettings|null, is_set: bool, usage_known: bool, rows: list<BudgetRow>, guests: BudgetGuests, stopped: list<string>, stopped_until: \DateTimeImmutable|null, skill: string|null, settings_known: bool, from_config: bool}
     */
    private function budget(): array
    {
        $now = $this->clock->now();
        $source = $this->read('настройки общего бюджета', fn (): array => ['settings' => $this->budgets->current()]);
        $settings = $source['settings'] ?? null;

        return $this->budgetView($now, $settings, $this->readBudgetUsage($now)) + [
            'settings_known' => null !== $source,
            // Строки в таблице ещё нет, но начальный бюджет уже действует.
            'from_config' => null !== $settings && false === $this->read('источник общего бюджета', fn (): bool => $this->budgets->isSaved()),
        ];
    }

    /** @return array<string, array{all: int, skill: int, guests: int, reserved?: int, skill_reserved?: int, guests_reserved?: int}>|null */
    private function readBudgetUsage(\DateTimeImmutable $now, ?string $skill = null, bool $withReserve = true): ?array
    {
        $occupied = $withReserve
            ? $this->read('занято с разбивкой резерва', fn (): array => $this->journal->occupied($now, $skill, withReserve: true))
            : null;

        return $occupied ?? $this->read('занято в бюджете', fn (): array => $this->journal->occupied($now, $skill));
    }

    /**
     * Пределы, занятое и состояние по всем календарным периодам.
     *
     * @param array<string, array{all: int, skill: int, guests: int, reserved?: int, skill_reserved?: int, guests_reserved?: int}>|null $occupied
     *
     * @return BudgetView
     */
    private function budgetView(\DateTimeImmutable $now, ?BudgetSettings $settings, ?array $occupied, ?string $skill = null): array
    {
        $rows = [];
        $stopped = [];
        $stoppedUntil = null;
        foreach (Period::ALL as $period) {
            $limit = null === $skill ? $settings?->limit($period) : $settings?->skillLimit($period, $skill);
            $spent = $occupied[$period][null === $skill ? 'all' : 'skill'] ?? null;
            $until = Period::end($period, $now);
            $mark = \sprintf('stop:%s:%s', $period, null === $skill ? BudgetAlert::ALL : 'skill:'.$skill);
            $state = match (true) {
                null === $limit || null === $settings => 'none',
                ($settings->marks[$mark] ?? null) === Period::key($period, $now) => 'stop',
                null === $spent => 'unknown',
                $spent >= $limit => 'exhausted',
                $spent * 100 >= $limit * $settings->warnPercent => 'warn',
                default => 'ok',
            };
            if ('stop' === $state) {
                $stopped[] = Period::TITLES[$period];
                $stoppedUntil = null === $stoppedUntil ? $until : max($stoppedUntil, $until);
            }
            $rows[] = [
                'period' => $period, 'title' => Period::TITLES[$period], 'spent' => $spent, 'limit' => $limit,
                'reserved' => $occupied[$period][null === $skill ? 'reserved' : 'skill_reserved'] ?? null,
                'remaining' => null === $limit || null === $spent ? null : max(0, $limit - $spent),
                'percent' => null === $limit || 0 === $limit || null === $spent ? null : (int) min(100, intdiv($spent * 100, $limit)),
                'state' => $state, 'until' => $until,
            ];
        }
        $guestsSpent = $occupied[Period::DAY]['guests'] ?? null;
        $guestsLimit = $settings?->guestsDay;
        $guestsMark = implode(':', [BudgetAlert::STOP, Period::DAY, BudgetAlert::GUESTS]);

        return [
            'settings' => $settings,
            'is_set' => $settings?->isSet() ?? false,
            'usage_known' => null !== $occupied,
            'rows' => $rows,
            'guests' => [
                'spent' => $guestsSpent, 'limit' => $guestsLimit,
                'reserved' => $occupied[Period::DAY]['guests_reserved'] ?? null,
                'remaining' => null === $guestsLimit || null === $guestsSpent ? null : max(0, $guestsLimit - $guestsSpent),
                'percent' => null === $guestsLimit || 0 === $guestsLimit || null === $guestsSpent ? null : (int) min(100, intdiv($guestsSpent * 100, $guestsLimit)),
                'state' => match (true) {
                    null === $guestsLimit => 'none',
                    ($settings->marks[$guestsMark] ?? null) === Period::key(Period::DAY, $now) => 'stop',
                    null === $guestsSpent => 'unknown',
                    $guestsSpent >= $guestsLimit => 'exhausted',
                    default => 'ok',
                },
            ],
            'stopped' => $stopped,
            'stopped_until' => $stoppedUntil,
            'skill' => $skill,
        ];
    }

    /**
     * Доли навыков: те же строки, что у общего бюджета, но по каждому навыку со своей долей.
     *
     * @param array{settings: BudgetSettings|null} $budget
     *
     * @return array<string, BudgetView>
     */
    private function skillBudgets(array $budget): array
    {
        $result = [];
        $now = $this->clock->now();
        foreach (array_keys($budget['settings']->shares ?? []) as $key) {
            $key = (string) $key;
            if ($this->skills->has($key)) {
                $result[$key] = $this->budgetView($now, $budget['settings'], $this->readBudgetUsage($now, $key, withReserve: false), $key);
            }
        }

        return $result;
    }

    /**
     * Динамика, «кто потратил» и отказы. Каждый кусок читается отдельно: сбой чтения одного не прячет остальные.
     *
     * @param array{settings: BudgetSettings|null} $budget
     * @param array<string, \DateTimeImmutable>    $periods
     *
     * @return array<string, mixed> ключ с null — этот кусок прочитать не удалось
     */
    private function budgetReport(array $budget, array $periods): array
    {
        $until = $periods['today']->modify('+1 day');

        $who = [];
        foreach (['today', 'week'] as $name) {
            foreach ([Call::PERSON, Call::GUEST] as $caller) {
                $who[$name][$caller] = $this->read('кто потратил', fn (): array => $this->report->topSubjects($periods[$name], $caller, until: $until));
            }
        }

        return [
            'has_calls' => $this->read('журнал вызовов', fn (): bool => $this->report->hasCalls()),
            'chart' => $this->read('расход по дням', function () use ($periods, $budget): array {
                $days = $this->report->dailySpend($periods['today']);
                $limit = $budget['settings']?->limit(Period::DAY);

                return ['total' => array_sum($days), 'wide' => SpendChart::build($days, $limit), 'compact' => SpendChart::build($days, $limit, compact: true)];
            }),
            'who' => $who,
            'from' => array_map(static fn (\DateTimeImmutable $date): string => $date->format('Y-m-d'), $periods),
            'to' => $periods['today']->format('Y-m-d'),
            'refusals' => $this->read('отказы', fn (): array => $this->report->refusals($periods['week'], [Call::PERSON, Call::GUEST], $until)),
            'eval_refusals' => $this->read('отказы в эталонных прогонах', fn (): int => array_sum(array_column($this->report->refusals($periods['week'], [Call::EVAL], $until), 'calls'))),
        ];
    }

    /**
     * Читает кусок страницы. Сбой базы не роняет страницу: кусок показывается как «не удалось прочитать», причина идёт в лог.
     */
    private function read(string $what, \Closure $read): mixed
    {
        try {
            return $read();
        } catch (DbalException $e) {
            $this->logReadFailure($what, $e);

            return null;
        }
    }

    private function logReadFailure(string $what, \Throwable $e): void
    {
        $this->logger?->error('Администрирование ИИ: не удалось обработать «{what}»: {class} в {file}:{line}.', [
            'what' => $what, 'class' => $e::class, 'file' => $e->getFile(), 'line' => $e->getLine(),
        ]);
    }

    /**
     * @param array<string, \DateTimeImmutable>|null $periods
     *
     * @return array<string, array{calls: int, cost_micro_rub: int, pending: int, prompt_tokens: int, completion_tokens: int, cached_tokens: int}>
     */
    private function spend(?string $skill, ?array $periods = null): array
    {
        $periods ??= $this->periods();
        $until = $periods['today']->modify('+1 day');
        $result = [];
        foreach ($periods as $name => $since) {
            $result[$name] = $this->journal->totals($since, $skill, $until);
        }

        return $result;
    }

    /**
     * @param 'skill'|'model'                   $by
     * @param array<string, \DateTimeImmutable> $periods
     *
     * @return array<string, array<string, array{calls: int, cost_micro_rub: int, prompt_tokens: int, completion_tokens: int, cached_tokens: int}>>
     */
    private function spendBy(string $by, array $periods): array
    {
        $until = $periods['today']->modify('+1 day');
        $result = [];
        foreach ($periods as $name => $since) {
            foreach ($this->journal->totalsBy($by, $since, $until) as $key => $totals) {
                $result[$key][$name] = $totals;
            }
        }
        ksort($result);

        return $result;
    }

    /**
     * @return array<string, \DateTimeImmutable>
     */
    private function periods(): array
    {
        $today = $this->clock->now()->setTime(0, 0);

        return ['today' => $today, 'week' => $today->modify('-6 days'), 'month' => $today->modify('-29 days')];
    }
}
