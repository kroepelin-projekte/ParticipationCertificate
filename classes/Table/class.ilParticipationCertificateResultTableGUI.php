<?php

use ILIAS\Data\Factory;
use ILIAS\Data\DateFormat\DateFormat;
use ILIAS\UI\Component\Table as I;
use ILIAS\Data\Range;
use ILIAS\Data\Order;
use ILIAS\UI\URLBuilder;
use ILIAS\Data\URI;
use ILIAS\UI\URLBuilderToken;
use ILIAS\UI\Component\Input\Container\Filter\Standard;
use ILIAS\UI\Component\Table\DataRetrieval;
use ILIAS\UI\Component\Table\DataRowBuilder;
use SRAG\ILIAS\Plugins\LearningObjectiveSuggestions\LearningObjective\LearningObjectiveCourse;
use SRAG\ILIAS\Plugins\LearningObjectiveSuggestions\Notification\Notification;
use SRAG\ILIAS\Plugins\LearningObjectiveSuggestions\Suggestion\LearningObjectiveSuggestion;

/**
 * Class ilParticipationCertificateResultTableGUI
 */
#[AllowDynamicProperties]
class ilParticipationCertificateResultTableGUI
{
    public const string IDENTIFIER = 'ilpartusr';

    public const int DEFAULT_ROWS_PER_PAGE = 25;

    /**
     * Columns that can be sorted (all are part of ilPartCertUserData)
     */
    private const array SORTABLE_FIELDS = ['loginname', 'firstname', 'lastname'];

    /** Record key with the percentages rating the progress cells; not a column, so not exported */
    public const string PROGRESS_PERCENTAGES = 'progress_percentages';

    private const string PROGRESS_CSS_CLASS = 'dhbw-pc-progress';

    public const string ACTION_SUGGESTIONS_SEND = 'suggestions_send';

    /** Record key: suggestions exist, but no mail was sent yet; not a column, so not exported */
    public const string CAN_SEND_SUGGESTIONS = 'can_send_suggestions';

    public const string GREEN_PROGRESS = 'dhbw-pc-progress--green';

    public const string ORANGE_PROGRESS = 'dhbw-pc-progress--orange';

    public const string RED_PROGRESS = 'dhbw-pc-progress--red';

    public const string NO_PROGRESS = 'dhbw-pc-progress--neutral';

    private ilParticipationCertificateAccess $cert_access;

    protected Factory $df;

    protected DateFormat $current_user_date_format;

    protected URLBuilderToken $action_parameter_token;

    protected URLBuilderToken $row_id_token;

    protected ilParticipationCertificatePlugin $pl;

    protected ilTabsGUI $tabs;

    protected ilCtrl $ctrl;

    private int $ref_id;

    private ?string $firstname = null;

    private ?string $lastname = null;

    /**
     * Filtered user data, loaded once per request (row count + rows)
     * @var array<int, ilPartCertUserData>|null
     */
    private ?array $filtered_user_data = null;

    /** @var array{start: ?DateTimeImmutable, end: ?DateTimeImmutable}|null */
    private ?array $progress_period = null;

    /**
     * @var ilParticipationCertificateResultGUI
     */
    protected ?object $parent_obj;

    protected array $filter = array();

    protected array $usr_ids;

    protected ?string $ementoring = null;

    private \ILIAS\UI\Factory $ui_factory;

    public function __construct()
    {
        global $DIC;

        $this->ui_factory = $DIC->ui()->factory();
        $this->df = new Factory();
        $this->current_user_date_format = $this->df->dateFormat()->withTime24(
            $DIC->user()->getDateFormat()
        );
        $this->pl = ilParticipationCertificatePlugin::getInstance();

        $this->ctrl = $DIC->ctrl();
        $this->tabs = $DIC->tabs();
        $this->pl = ilParticipationCertificatePlugin::getInstance();
        $this->ref_id = ilParticipationCertificateHelper::fetchUrlParameter('ref_id', 'string');

        $this->cert_access = new ilParticipationCertificateAccess($this->ref_id);
        $this->usr_ids = $this->cert_access->getUserIdsOfGroup();
        $this->range = [ null, null ];
        $this->order = null;

        $ementoring = ilParticipationCertificateConfig::getConfig('enable_ementoring', $this->ref_id);
        if ($ementoring === null) {
            $ementoring = true;
        } else {
            $ementoring = boolval($ementoring);
        }
        $this->ementoring = $ementoring;
    }

    /**
     * @throws ilCtrlException
     */
    public function getTableForRepresentation(
        ?string $firstname = null,
        ?string $lastname = null
    ): I\Data {
        global $DIC;

        $this->setFilter($firstname, $lastname);

        $actions = $this->getActions((bool) $this->ementoring);
        $request = $DIC->http()->request();

        $data_retrieval = $this->getDataRetrieval();
        $columns = $this->getColumsForRepresentation();

        $table = $this->ui_factory->table()->data($data_retrieval, '', $columns)
                                  ->withId(self::IDENTIFIER . '_' . $this->ref_id)
                                  ->withRange(new Range(0, self::DEFAULT_ROWS_PER_PAGE));

        if ($this->cert_access->hasCurrentUserWriteAccess()) {
            $table = $table->withActions($actions);
        }

        return $table->withRequest($request);

    }

    /**
     * @param string|null $firstname
     * @param string|null $lastname
     * @return void
     */
    public function setFilter(
        ?string $firstname = null,
        ?string $lastname = null
    ): void {
        $this->firstname = $firstname;
        $this->lastname = $lastname;
        $this->filtered_user_data = null;
    }

    /**
     * @return DataRetrieval
     */
    private function getDataRetrieval(): I\DataRetrieval
    {
        $data_retrieval = new class (
            $this->ementoring,
            $this->pl,
            $this->usr_ids,
            $this->range,
            $this->order,
            $this->ref_id,
            $this->getRecords(...),
            $this->getTotalRowCount(...),
            $this->decorateProgressCells(...),
            $this->firstname,
            $this->lastname
        ) implements DataRetrieval {
            private bool $ementoring;

            private ilParticipationCertificatePlugin $pl;

            private array $usr_ids;

            private array $range;

            private mixed $order;

            private int $ref_id;

            private ?string $firstname;

            private ?string $lastname;

            private Closure $records;

            private Closure $total_count;

            private Closure $progress_decorator;

            /**
             * @param bool                             $ementoring
             * @param ilParticipationCertificatePlugin $pl
             * @param array                            $usr_ids
             * @param array                            $range
             * @param mixed                            $order
             * @param int                              $ref_id
             * @param Closure                          $records
             * @param Closure                          $total_count
             * @param string|null                      $firstname
             * @param string|null                      $lastname
             */
            public function __construct(
                bool $ementoring,
                ilParticipationCertificatePlugin $pl,
                array $usr_ids,
                array $range,
                mixed $order,
                int $ref_id,
                Closure $records,
                Closure $total_count,
                Closure $progress_decorator,
                ?string $firstname,
                ?string $lastname
            ) {
                $this->ementoring = $ementoring;
                $this->pl = $pl;
                $this->usr_ids = $usr_ids;
                $this->range = $range;
                $this->order = $order;
                $this->ref_id = $ref_id;
                $this->firstname = $firstname;
                $this->lastname = $lastname;
                $this->records = $records;
                $this->total_count = $total_count;
                $this->progress_decorator = $progress_decorator;
            }

            /**
             * @param DataRowBuilder $row_builder
             * @param array          $visible_column_ids
             * @param Range          $range
             * @param Order          $order
             * @param mixed          $additional_viewcontrol_data
             * @param mixed          $filter_data
             * @param mixed          $additional_parameters
             * @return Generator
             */
            public function getRows(
                I\DataRowBuilder $row_builder,
                array $visible_column_ids,
                Range $range,
                Order $order,
                mixed $additional_viewcontrol_data,
                mixed $filter_data,
                mixed $additional_parameters
            ): \Generator {
                $data = ($this->records)($range, $order);

                $ementoring_is_active = false;
                if ($this->ementoring) {
                    $ementoring_is_active = true;
                }

                foreach ($data as $key => $record) {
                    yield $row_builder->buildDataRow($record['usr_id'] . '_' . $ementoring_is_active, ($this->progress_decorator)($record))
                                      ->withDisabledAction(
                                          ilParticipationCertificateResultTableGUI::ACTION_SUGGESTIONS_SEND,
                                          !($record[ilParticipationCertificateResultTableGUI::CAN_SEND_SUGGESTIONS] ?? false)
                                      );
                }
            }

            /**
             * @param mixed $additional_viewcontrol_data
             * @param mixed $filter_data
             * @param mixed $additional_parameters
             * @return int|null
             */
            public function getTotalRowCount(
                mixed $additional_viewcontrol_data,
                mixed $filter_data,
                mixed $additional_parameters
            ): ?int {
                return ($this->total_count)();
            }
        };
        return $data_retrieval;
    }

    /**
     * Number of rows after applying the name filter (cheap: only user data is loaded)
     */
    public function getTotalRowCount(): int
    {
        return count($this->getFilteredUserData());
    }

    /**
     * @return array<int, ilPartCertUserData> keyed by usr_id
     */
    private function getFilteredUserData(): array
    {
        if ($this->filtered_user_data === null) {
            $arr_usr_data = ilPartCertUsersData::getData($this->pl, $this->usr_ids);
            $this->filtered_user_data = $this->excludeUserIdIfFiltered($arr_usr_data);
        }

        return $this->filtered_user_data;
    }

    /**
     * Sorts the user data by the table order and cuts out the requested page.
     * The expensive result data is only computed for the users of that page.
     *
     * @param array<int, ilPartCertUserData> $arr_usr_data
     * @return array<int, ilPartCertUserData>
     */
    private function sortAndSliceUserData(array $arr_usr_data, ?Range $range, ?Order $order): array
    {
        if ($order !== null) {
            $order_fields = array_filter(
                $order->get(),
                static fn(string $field): bool => in_array($field, self::SORTABLE_FIELDS, true),
                ARRAY_FILTER_USE_KEY
            );

            if ($order_fields !== []) {
                $getters = [
                    'loginname' => static fn(ilPartCertUserData $u): string => (string) $u->getPartCertUserName(),
                    'firstname' => static fn(ilPartCertUserData $u): string => (string) $u->getPartCertFirstname(),
                    'lastname' => static fn(ilPartCertUserData $u): string => (string) $u->getPartCertLastname(),
                ];

                uasort($arr_usr_data, static function (ilPartCertUserData $a, ilPartCertUserData $b) use ($order_fields, $getters): int {
                    foreach ($order_fields as $field => $direction) {
                        $cmp = strnatcasecmp($getters[$field]($a), $getters[$field]($b));
                        if ($cmp !== 0) {
                            return $direction === Order::DESC ? -$cmp : $cmp;
                        }
                    }
                    return 0;
                });
            }
        }

        if ($range !== null) {
            $arr_usr_data = array_slice($arr_usr_data, $range->getStart(), $range->getLength(), true);
        }

        return $arr_usr_data;
    }

    /**
     * @param Range|null $range
     * @param Order|null $order
     * @return array
     */
    public function getRecords(?Range $range = null, ?Order $order = null): array
    {
        $arr_usr_data = $this->sortAndSliceUserData($this->getFilteredUserData(), $range, $order);
        if ($arr_usr_data === []) {
            return [];
        }

        $page_usr_ids = array_map('intval', array_keys($arr_usr_data));
        $course_obj_id = ilObject::_lookupObjectId((int) $this->ref_id);
        $suggestion_course = self::getSuggestionCourse((int) $this->ref_id);
        $suggestions_sendable = $suggestion_course !== null && !$suggestion_course->getIsCalculationInactive();

        $arr_initial_test_states = ilCrsInitialTestStates::getData($page_usr_ids, $this->cert_access->getCourseRefId());
        $arr_learn_reached_percentages = ilLearnObjectSuggResults::getData($course_obj_id, $page_usr_ids);
        $arr_final_tests = ilLearnObjectFinalTestStates::getDataByCourseObjId($course_obj_id, $page_usr_ids);
        $source_ref_ids = ParticipationCertificateHelper::getSourceRefIds($this->ref_id);
        $arr_new_iass_states = ilIassStatesMulti::getData($page_usr_ids, $source_ref_ids);
        $arr_excercise_states = ilExcerciseStates::getData($page_usr_ids, $this->ref_id);
        $calculation_type = ilParticipationCertificateConfig::getConfig('calculation_type_processing_state_suggested_objectives', $this->ref_id);
        // Same format as ilLearnObjectSuggResult::getAveragePercentage() for these calculation types
        $no_suggestion_result = in_array(
            (int) ($calculation_type ?? ilLearnObjectSuggResult::CALC_TYPE_BY_POINTS),
            [ilLearnObjectSuggResult::CALC_TYPE_BY_COMPLETED_OBJECTIVE, ilLearnObjectSuggResult::CALC_TYPE_HIGHEST_VALUE],
            true
        ) ? '0/0' : '0%';
        $sessions = ParticipationCertificateHelper::getSessions($source_ref_ids);
        $count_sessions = count($sessions);
        $attended_sessions = ParticipationCertificateHelper::countAttendedSessions($sessions, $page_usr_ids);

        $rows = array();
        foreach ($arr_usr_data as $usr_id => $user_data) {
            $row = array();
            $row['usr_id'] = $usr_id;
            $row[self::PROGRESS_PERCENTAGES] = ['result_qualifing_tests' => 0, 'eMentoring_percentage' => 0];
            $row['loginname'] = htmlspecialchars((string) $user_data->getPartCertUserName(), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

            $row['firstname'] = '';
            if ($user_data->getPartCertFirstname() != null) {
                $row['firstname'] = htmlspecialchars((string) $user_data->getPartCertFirstname(), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            }

            $row['lastname'] = '';
            if ($user_data->getPartCertLastname() != null) {
                $row['lastname'] = htmlspecialchars((string) $user_data->getPartCertLastname(), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            }

            $row['initial_test_finished'] = $this->pl->txt('no');
            if (key_exists($usr_id, $arr_initial_test_states) && is_object($arr_initial_test_states[$usr_id])) {
                $row['initial_test_finished'] = $arr_initial_test_states[$usr_id]->getCrsitestItestSubmitted();
                if ($row['initial_test_finished'] == 1) {
                    $row['initial_test_finished'] = $this->pl->txt('yes');
                } else {
                    $row['initial_test_finished'] = $this->pl->txt('no');
                }
            }

            if ((key_exists($usr_id, $arr_learn_reached_percentages)) && (is_object($arr_learn_reached_percentages[$usr_id]))) {
                $row['result_qualifing_tests'] = $arr_learn_reached_percentages[$usr_id]->getAveragePercentage($calculation_type, true);
                $row[self::PROGRESS_PERCENTAGES]['result_qualifing_tests'] = (int) $arr_learn_reached_percentages[$usr_id]->getAveragePercentage($calculation_type);
            } else {
                $row['result_qualifing_tests'] = $no_suggestion_result;
            }

            $rec_array = [];
            $array_results = [];
            if (key_exists($usr_id, $arr_final_tests) && (is_array($arr_final_tests[$usr_id]))) {

                foreach ($arr_final_tests[$usr_id] as $usr_objectives) {
                    if (is_array($usr_objectives)) {
                        foreach ($usr_objectives as $rec) {

                            if ($rec->getObjectivesSuggested()) {
                                if (!array_key_exists($rec->getLocftestObjectiveId(), $rec_array)) {
                                    $rec_array[$rec->getLocftestObjectiveId()] = htmlspecialchars((string) $rec->getLocftestLearnObjectiveTitle(), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '<br/>';
                                }

                                $loc_test_percentage = $rec->getLocftestPercentage();
                                $percentage_text = ($loc_test_percentage !== null) ? round($loc_test_percentage, 0) . '%' : '0%';

                                /**
                                 * @var ilLearnObjectFinalTestState $rec
                                 */
                                $rec_array[$rec->getLocftestObjectiveId()] .= '- ' . $percentage_text .
                                    ' ' . htmlspecialchars((string) $rec->getLocftestObjectiveTitle(), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '<br/>';
                            }
                        }
                    }
                }

                $array_results = $rec_array;
                $row['results_qualifing_tests'] = implode('<br/><br/>', $array_results);

            } else {
                $row['results_qualifing_tests'] = $this->pl->txt('no_tests');
            }

            $count_passed = 0;
            $count_tests = 0;
            if (key_exists($usr_id, $arr_new_iass_states) && is_array($arr_new_iass_states[$usr_id])) {
                foreach ($arr_new_iass_states[$usr_id] as $item) {
                    $count_passed = $count_passed + $item->getPassed();
                    $count_tests = $count_tests + $item->getTotal();
                }
            }

            $count_tests = $count_tests + $count_sessions;
            $count_passed = $count_passed + ($attended_sessions[(int) $usr_id] ?? 0);

            if ($count_tests > 0) {
                $percentage = $count_passed / $count_tests * 100;
                switch ($count_tests) {
                    case 1:
                        if ($count_passed == 1) {
                            $row['eMentoring_finished'] = ilUtil::img('./' . ilParticipationCertificatePlugin::PLUGIN_DIRECTORY . '/templates/images/passed.svg');
                        } else {
                            $row['eMentoring_finished'] = ilUtil::img('./' . ilParticipationCertificatePlugin::PLUGIN_DIRECTORY . '/templates/images/failed.svg');
                        }
                        break;
                    default:
                        $row['eMentoring_finished'] = $count_passed . '/' . $count_tests;
                        break;
                }
            } else {
                $row['eMentoring_finished'] = ilUtil::img('./' . ilParticipationCertificatePlugin::PLUGIN_DIRECTORY . '/templates/images/not_attempted.svg');
            }

            if (key_exists($usr_id, $arr_excercise_states) && is_object($arr_excercise_states[$usr_id])) {
                $row['eMentoring_percentage'] = $arr_excercise_states[$usr_id]->getPassed() . '/' . $arr_excercise_states[$usr_id]->getTotal();
                $row[self::PROGRESS_PERCENTAGES]['eMentoring_percentage'] = $arr_excercise_states[$usr_id]->getPassedPercentage();
            } else {
                $row['eMentoring_percentage'] = '0/0';
            }

            $is_notification_sent = self::isSuggestionNotificationSent((int) $usr_id, $course_obj_id);
            $notification_sent = $is_notification_sent ? $this->pl->txt('yes') : $this->pl->txt('no');

            /** @var getLearnSugg[] $suggestions */
            $suggestions = getLearnSuggs::getData($usr_id, $course_obj_id);

            $created_dates = array_filter(array_map(
                static fn(getLearnSugg $suggestion): ?string => $suggestion->getSuggCreatedAt(),
                $suggestions
            ));

            $created_at = '';
            if (!empty($created_dates)) {
                $created_at_datetime = new \DateTimeImmutable(min($created_dates));
                $created_at = $created_at_datetime->format('d.m.Y H:i');
            }
            $row['generated_at'] = $created_at;

            $suggestion_titles = [];
            foreach ($suggestions as $suggestion) {
                $suggestion_titles[] = htmlspecialchars($suggestion->getSuggObjTitle(), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            }
            $row['suggestions'] = implode('<br>', $suggestion_titles);

            $row['notification_sent'] = $notification_sent;
            $row[self::CAN_SEND_SUGGESTIONS] = $suggestions_sendable
                && !$is_notification_sent
                && $suggestions !== []
                && self::hasActiveSuggestions((int) $usr_id, $course_obj_id);

            $rows[] = $row;
        }
        return $rows;
    }

    /** Web table only; the export uses the plain records */
    private function decorateProgressCells(array $record): array
    {
        foreach ($record[self::PROGRESS_PERCENTAGES] ?? [] as $key => $percentage) {
            if (isset($record[$key])) {
                $record[$key] = $this->renderProgressBadge((string) $record[$key], (int) $percentage);
            }
        }
        unset($record[self::PROGRESS_PERCENTAGES]);

        return $record;
    }

    private function renderProgressBadge(string $text, int $percentage): string
    {
        [$css_class, $target] = $this->rateProgress($percentage);

        $title = '';
        if ($target !== null) {
            $title = ' title="' . htmlspecialchars(
                sprintf($this->pl->txt('progress_target'), $target),
                ENT_QUOTES | ENT_SUBSTITUTE,
                'UTF-8'
            ) . '"';
        }

        return '<span class="' . self::PROGRESS_CSS_CLASS . ' ' . $css_class . '"' . $title . '>'
            . htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</span>';
    }

    /**
     * @return array{0: string, 1: ?int} CSS class, target percentage while the period is running
     */
    private function rateProgress(int $percentage): array
    {
        ['start' => $start, 'end' => $end] = $this->getProgressPeriod();

        if ($start === null || $end === null) {
            return [$percentage >= 80 ? self::GREEN_PROGRESS : self::RED_PROGRESS, null];
        }

        $now = new DateTimeImmutable();
        if ($now < $start) {
            return [self::NO_PROGRESS, null];
        }

        if ($now > $end) {
            return [$percentage >= 90 ? self::GREEN_PROGRESS : self::RED_PROGRESS, null];
        }

        $rest_days = $end->diff($now)->days;
        $total_days = max(1, $end->diff($start)->days);
        $target = 100 - ($rest_days / $total_days * 100);

        if ($percentage >= 90 || $percentage >= ($target - 30)) {
            $css_class = self::GREEN_PROGRESS;
        } elseif ($percentage >= ($target - 40)) {
            $css_class = self::ORANGE_PROGRESS;
        } else {
            $css_class = self::RED_PROGRESS;
        }

        return [$css_class, (int) round($target)];
    }

    /**
     * @return array{start: ?DateTimeImmutable, end: ?DateTimeImmutable}
     */
    private function getProgressPeriod(): array
    {
        if ($this->progress_period === null) {
            $this->progress_period = [
                'start' => $this->parsePeriodDate(ilParticipationCertificateConfig::getConfig('period_start', $this->ref_id)),
                'end' => $this->parsePeriodDate(ilParticipationCertificateConfig::getConfig('period_end', $this->ref_id)),
            ];
        }

        return $this->progress_period;
    }

    private function parsePeriodDate(?string $value): ?DateTimeImmutable
    {
        if ($value === null || $value === '') {
            return null;
        }
        // stored as d.m.Y; '!' resets the time to midnight
        $date = DateTimeImmutable::createFromFormat('!d.m.Y', $value);

        return $date === false ? null : $date;
    }

    public static function isSuggestionNotificationSent(int $user_id, int $course_obj_id): bool
    {
        /** @var Notification|null $notification */
        $notification = Notification::where([
            'user_id' => $user_id,
            'course_obj_id' => $course_obj_id
        ])->first();

        return $notification !== null && !empty($notification->getSentAt());
    }

    /**
     * Only these suggestions are mailed by the LOS plugin (SendSuggestions::getSQL()).
     */
    public static function hasActiveSuggestions(int $user_id, int $course_obj_id): bool
    {
        return LearningObjectiveSuggestion::where([
            'user_id' => $user_id,
            'course_obj_id' => $course_obj_id,
            'is_calculation_active' => 1
        ])->hasSets();
    }

    /**
     * LOS course for the ref_id; null if it is no course (e.g. a group).
     */
    public static function getSuggestionCourse(int $ref_id): ?LearningObjectiveCourse
    {
        if (ilObject::_lookupType($ref_id, true) !== 'crs') {
            return null;
        }

        return new LearningObjectiveCourse(new ilObjCourse($ref_id, true));
    }

    /**
     * @param array $user_data
     * @return array
     */
    private function excludeUserIdIfFiltered(array $user_data): array
    {
        foreach ($user_data as $user_id => $user) {
            if ((!empty($this->firstname) && $user->getPartCertFirstname() !== $this->firstname) ||
                (!empty($this->lastname) && $user->getPartCertLastname() !== $this->lastname)
            ) {
                unset($user_data[$user_id]);

                $this->usr_ids = array_values(array_filter($this->usr_ids, function ($value) use ($user_id) {
                    return $value !== $user_id;
                }));
            }
        }
        return $user_data;
    }

    /**
     * @return array
     */
    public function getColumsForRepresentation(): array
    {
        $write_access = $this->cert_access->hasCurrentUserWriteAccess();

        $factory = $this->ui_factory;

        if ($write_access) {
            $cols['loginname'] = $factory->table()->column()
                                   ->text($this->pl->txt('loginname'))
                                   ->withIsSortable(true)
                                   ->withIsOptional(true);
        }
        $cols['firstname'] = $factory->table()->column()
                               ->text($this->pl->txt('cols_firstname'))
                               ->withIsSortable($write_access);
        $cols['lastname'] = $factory->table()->column()
                              ->text($this->pl->txt('cols_lastname'))
                              ->withIsSortable($write_access);
        $cols['initial_test_finished'] = $factory->table()->column()
                                           ->text($this->pl->txt('cols_initial_test_finished'))
                                           ->withIsSortable(false);
        $cols['result_qualifing_tests'] = $factory->table()->column()
                                            ->text($this->pl->txt('cols_result_qualifying'))
                                            ->withIsSortable(false);
        $cols['results_qualifing_tests'] = $factory->table()->column()
                                             ->text($this->pl->txt('cols_results_qualifying'))
                                             ->withIsSortable(false)
                                             ->withIsOptional(true, false);

        if ($this->ementoring or $write_access) {
            $cols['eMentoring_finished'] = $factory->table()->column()
                                             ->text($this->pl->txt('cols_eMentoring_finished'))
                                             ->withIsSortable(false)
                                             ->withIsOptional(true, $this->ementoring);
            $cols['eMentoring_percentage'] = $factory->table()->column()
                                               ->text($this->pl->txt('cols_eMentoring_percentage'))
                                               ->withIsSortable(false)
                                               ->withIsOptional(true, $this->ementoring);
        }

        $cols['generated_at'] = $factory->table()->column()
                                        ->text($this->pl->txt('generated_at'))
                                        ->withIsOptional(true, true)
                                        ->withIsSortable(false);

        $cols['suggestions'] = $factory->table()->column()
                                 ->text($this->pl->txt('suggestions'))
                                 ->withIsOptional(true, true)
                                 ->withIsSortable(false);
        $cols['notification_sent'] = $factory->table()->column()
                                       ->text($this->pl->txt('notification_sent'))
                                       ->withIsOptional(true, true)
                                       ->withIsSortable(false);

        return $cols;
    }

    /**
     * @throws ilCtrlException
     */
    private function getActions(bool $ementoring_is_active): array
    {
        global $DIC;

        $f = $DIC->ui()->factory();
        $uri = $this->buildURI();
        $url_builder = new URLBuilder($uri);
        [$url_builder, $this->action_parameter_token, $this->row_id_token] =
            $url_builder->acquireParameters(
                ['config'],
                'action',
                'entry'
            );

        if ($ementoring_is_active) {
            $actions['print_with_ementorining'] = $f->table()->action()->single(
                $this->pl->txt('list_print_with'),
                $url_builder->withParameter($this->action_parameter_token, 'print_with_ementorining'),
                $this->row_id_token
            );

            $actions['print_selected_with_ementorining'] = $f->table()->action()->multi(
                $this->pl->txt('list_print_with'),
                $url_builder->withParameter($this->action_parameter_token, 'print_selected_with_ementorining'),
                $this->row_id_token
            );
        }

        $actions['print_without_ementorining'] = $f->table()->action()->single(
            $this->pl->txt('list_print_without'),
            $url_builder->withParameter($this->action_parameter_token, 'print_without_ementorining'),
            $this->row_id_token
        );

        if ($this->cert_access->hasCurrentUserWriteAccess()) {
            $actions['show_all_results'] = $f->table()->action()->single(
                $this->pl->txt('list_overview'),
                $url_builder->withParameter($this->action_parameter_token, 'show_all_results'),
                $this->row_id_token
            );
        }

        $actions['print_selected_without_ementorining'] = $f->table()->action()->multi(
            $this->pl->txt('list_print_without'),
            $url_builder->withParameter($this->action_parameter_token, 'print_selected_without_ementorining'),
            $this->row_id_token
        );

        if ($this->cert_access->hasCurrentUserWriteAccess()) {
            $actions['show_selected_all_results'] = $f->table()->action()->multi(
                $this->pl->txt('list_overview'),
                $url_builder->withParameter($this->action_parameter_token, 'show_selected_all_results'),
                $this->row_id_token
            );
        }

        if ($this->cert_access->hasCurrentUserWriteAccess()) {
            $actions['adjust_results'] = $f->table()->action()->single(
                $this->pl->txt('list_results'),
                $url_builder->withParameter($this->action_parameter_token, 'adjust_results'),
                $this->row_id_token
            );
        }

        $actions['suggestions_regenerate'] = $f->table()->action()->single(
            $this->pl->txt('suggestions_regenerate'),
            $url_builder->withParameter($this->action_parameter_token, 'suggestions_regenerate'),
            $this->row_id_token
        );

        $actions[self::ACTION_SUGGESTIONS_SEND] = $f->table()->action()->single(
            $this->pl->txt('suggestions_send'),
            $url_builder->withParameter($this->action_parameter_token, self::ACTION_SUGGESTIONS_SEND),
            $this->row_id_token
        );

        return $actions;
    }

    /**
     * @return URI
     * @throws ilCtrlException
     */
    private function buildURI(): URI
    {
        global $DIC;

        return new URI(
            ILIAS_HTTP_PATH . '/' . $DIC->ctrl()->getLinkTargetByClass(
                \ilParticipationCertificateResultGUI::class,
                ilParticipationCertificateConfigGUI::CMD_ACTION
            )
        );
    }

    /**
     * @return Standard
     * @throws ilCtrlException
     */
    public function buildFilter(): Standard
    {
        global $DIC;

        $ui = $DIC->ui()->factory();

        $input_firstname = $ui->input()->field()->text($this->pl->txt('firstname'));
        $input_lastname = $ui->input()->field()->text($this->pl->txt('lastname'));

        $action = $DIC->ctrl()->getLinkTargetByClass(
            ilParticipationCertificateResultGUI::class,
            'applyFilter',
            '',
            false
        );

        $filter = $DIC->uiService()->filter()->standard(
            'filter-results',
            $action,
            [
                'firstname' => $input_firstname,
                'lastname' => $input_lastname,
            ],
            [true, true],
            true,
            true,
        );

        return $filter;
    }
}
