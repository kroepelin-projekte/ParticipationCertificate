<?php

use SRAG\ILIAS\Plugins\LearningObjectiveSuggestions\Config\CourseConfigProvider;
use SRAG\ILIAS\Plugins\LearningObjectiveSuggestions\User\StudyProgramQuery;
use SRAG\ILIAS\Plugins\LearningObjectiveSuggestions\Calculation\CalculateScoresAndSuggestions;
use SRAG\ILIAS\Plugins\LearningObjectiveSuggestions\Log\Log;
use SRAG\ILIAS\Plugins\LearningObjectiveSuggestions\Config\ConfigProvider;
use SRAG\ILIAS\Plugins\LearningObjectiveSuggestions\LearningObjective\LearningObjectiveCourse;
use SRAG\ILIAS\Plugins\LearningObjectiveSuggestions\User\User;

class TrackingTool
{
    public const int DEFAULT_REQUIRED_PERCENTAGE = 60;

    /** @var array<int, array<int, int|null>> crs_obj_id => objective_id => limit, per request */
    private static array $objective_required_percentages = [];

    /** @var array<int, array{0: int, 1: int}|null> course_ref_id => [min, max], per request */
    private static array $required_percentage_ranges = [];

    /**
     * Lowest and highest current pass limit of all objectives in the learning objective courses
     * of the course, independent of any user; inactive objectives and courses in the trash count
     * as in the rows. Objectives without qualifying test or limit are skipped; null if none is left.
     * @return array{0: int, 1: int}|null
     */
    public static function getRequiredPercentageRange(int $course_ref_id): ?array
    {
        global $DIC;

        if (array_key_exists($course_ref_id, self::$required_percentage_ranges)) {
            return self::$required_percentage_ranges[$course_ref_id];
        }

        $db = $DIC->database();
        $result = $db->query((new LearnObjectivesCoursesQuery())->getSQL(ilObject::_lookupObjectId($course_ref_id)));
        $crs_obj_ids = [];
        while ($row = $db->fetchAssoc($result)) {
            $crs_obj_ids[(int) $row['learn_objective_crs_obj_id']] = true;
        }

        $limits = [];
        foreach (array_keys($crs_obj_ids) as $crs_obj_id) {
            foreach (ilCourseObjective::_getObjectiveIds($crs_obj_id) as $objective_id) {
                $limit = self::lookupObjectiveRequiredPercentage($crs_obj_id, (int) $objective_id);
                if ($limit !== null && $limit > 0) {
                    $limits[] = $limit;
                }
            }
        }

        return self::$required_percentage_ranges[$course_ref_id] = $limits === [] ? null : [min($limits), max($limits)];
    }

    /**
     * Not suggested learning objectives, course data loaded once for all users.
     * @param int[] $user_ids
     * @return array<int, array{completed: int, total: int}> usr_id => counts
     */
    public static function getNotRecommendedLearningObjectivesForCertificates(
        array $user_ids,
        int $course_ref_id
    ): array {
        $user_ids = array_map('intval', $user_ids);
        $course_obj_id = ilObjCourse::_lookupObjectId($course_ref_id);
        $final_tests_states = ilLearnObjectFinalTestStates::getDataByCourseObjId($course_obj_id, $user_ids);
        $weights = null;

        $results = [];
        foreach ($user_ids as $user_id) {
            $learning_objectives = [];
            if (!empty($final_tests_states[$user_id])) {
                $weights ??= getFineWeights::getData($course_obj_id);
                $learning_objectives = self::buildTrackingToolLearningObjectives(
                    $user_id,
                    $course_obj_id,
                    $final_tests_states[$user_id],
                    $weights,
                    false
                );
            }
            $results[$user_id] = self::countNotRecommendedCompleted($learning_objectives);
        }
        return $results;
    }

    /**
     * @return array{completed: int, total: int}
     */
    private static function countNotRecommendedCompleted(array $learning_objectives): array
    {
        $completed = 0;
        $total = 0;

        foreach ($learning_objectives as $learning_objective) {
            if (!empty($learning_objective['suggested'])) {
                continue;
            }

            if (!empty($learning_objective['courses'])) {
                foreach ($learning_objective['courses'] as $learning_objectiveCourse) {

                    if ($learning_objectiveCourse['passed']) {
                        $completed++;
                    }
                    $total++;
                }
            }
        }
        return ['completed' => $completed, 'total' => $total];
    }

    /**
     * @param int         $user_id
     * @param string|null $ref_id
     * @return array
     */
    public static function getTrackingToolLearningObjectives(
        int $user_id,
        ?string $ref_id = null
    ): array {
        if (empty($ref_id)) {
            return [];
        }

        $course_obj_id = ilObjCourse::_lookupObjectId((int) $ref_id);
        $final_tests_states = ilLearnObjectFinalTestStates::getDataByCourseObjId($course_obj_id, [$user_id]);
        if (empty($final_tests_states[$user_id])) {
            return [];
        }

        return self::buildTrackingToolLearningObjectives(
            $user_id,
            $course_obj_id,
            $final_tests_states[$user_id],
            getFineWeights::getData($course_obj_id),
            true
        );
    }

    /**
     * @param array $final_tests_states_user master_crs_objective_id => ilLearnObjectFinalTestState[]
     */
    private static function buildTrackingToolLearningObjectives(
        int $user_id,
        int $course_obj_id,
        array $final_tests_states_user,
        array $weights,
        bool $with_required_percentages
    ): array {
        $learning_objectives = self::getLearningObjectives(
            self::sortByScore($user_id, $course_obj_id, $weights),
            $final_tests_states_user
        );

        return self::storeCoursesInLearningObjectives(
            $learning_objectives,
            self::getTrackingToolData([$user_id => $final_tests_states_user], $user_id, $with_required_percentages)
        );
    }

    /**
     * Current pass limit for display, 60 without qualifying test.
     */
    public static function getObjectiveRequiredPercentage(int $crs_obj_id, int $objective_id): int
    {
        return self::lookupObjectiveRequiredPercentage($crs_obj_id, $objective_id) ?? self::DEFAULT_REQUIRED_PERCENTAGE;
    }

    /**
     * Current pass limit of the objective's qualifying test as ILIAS determines it, null without qualifying test.
     */
    private static function lookupObjectiveRequiredPercentage(int $crs_obj_id, int $objective_id): ?int
    {
        if (!array_key_exists($objective_id, self::$objective_required_percentages[$crs_obj_id] ?? [])) {
            $test_ref_id = ilLOTestAssignments::getInstance($crs_obj_id)
                ->getTestByObjective($objective_id, ilLOSettings::TYPE_TEST_QUALIFIED);
            self::$objective_required_percentages[$crs_obj_id][$objective_id] = $test_ref_id > 0
                ? ilLOUtils::lookupObjectiveRequiredPercentage($crs_obj_id, $objective_id, $test_ref_id, 0.0)
                : null;
        }
        return self::$objective_required_percentages[$crs_obj_id][$objective_id];
    }

    /**
     * @param array $final_tests_states
     * @param int   $user_id
     * @return array
     */
    private static function getTrackingToolData(
        array $final_tests_states,
        int $user_id,
        bool $with_required_percentages
    ): array {
        $tracking_tool_data = [];
        $processed = [];

        foreach ($final_tests_states[$user_id] as $final_tests) {
            foreach ($final_tests as $key => $value) {
                /** @var ilLearnObjectFinalTestState $value */
                if ($value->getLocftestCrsObjId()) {
                    // check if data already exists
                    $crs_obj_id = $value->getLocftestCrsObjId();
                    $crs_objectiv_id = $value->getLocftestObjectiveId();
                    if (isset($processed[$crs_obj_id])) {
                        if (isset($processed[$crs_obj_id][$crs_objectiv_id])) {
                            continue;
                        }
                    }

                    $has_result = $value->getLocftestPercentage() !== null;
                    // Display follows the current setting, passing follows the limit stored with the result.
                    $required_percentage = null;
                    if ($with_required_percentages) {
                        $required_percentage = self::lookupObjectiveRequiredPercentage(
                            (int) $crs_obj_id,
                            (int) $crs_objectiv_id
                        ) ?? self::DEFAULT_REQUIRED_PERCENTAGE;
                    }

                    $tracking_tool_data[$value->getLocftestCrsObjId()][] = [
                        'master_crs_id' => $value->getLocftestMasterCrsId(),
                        'title' => $value->getLocftestObjectiveTitle(),
                        'test_percentage' => $value->getLocftestPercentage(),
                        'test_required_percentage' => $value->getLocftestQplsRequiredPercentage(),
                        'required_percentage' => $required_percentage,
                        // A result without points (e.g. a test only started) never counts as passed.
                        'passed' => $has_result
                            && $value->getLocftestPercentage() > 0
                            && $value->getLocftestPercentage() >= $value->getLocftestQplsRequiredPercentage(),
                    ];
                    $processed[$crs_obj_id][$crs_objectiv_id] = $user_id;
                }
            }
        }
        return $tracking_tool_data;
    }

    /**
     * @param array $learning_objectives
     * @param array $tracking_tool_data
     * @return array
     */
    private static function storeCoursesInLearningObjectives(
        array $learning_objectives,
        array $tracking_tool_data
    ): array {
        foreach ($learning_objectives as $key => $learning_objective) {
            foreach ($tracking_tool_data as $k => $data) {

                if ($key === $k) {
                    $completed = count(array_filter(array_column($data, 'passed')));
                    // Shared limit of all rows, null if they differ (or were not looked up).
                    $row_limits = array_unique(array_column($data, 'required_percentage'));
                    $learning_objectives[$key]['required_percentage'] = count($row_limits) === 1 ? reset($row_limits) : null;
                    $learning_objectives[$key]['courses'] = $data;
                    $learning_objectives[$key]['count_completed_courses'] = $completed;
                }
            }
        }
        return $learning_objectives;
    }

    /**
     * @param array $sorted
     * @param array $final_tests_states_user
     * @return array
     */
    private static function getLearningObjectives(array $sorted, array $final_tests_states_user): array
    {
        $learning_objectives = [];
        foreach ($sorted as $sort_key => $sort_arr) {

            if (array_key_exists($sort_key, $final_tests_states_user)) {
                /** @var ilLearnObjectFinalTestState $final_tests_state */
                $final_tests_states_course = $final_tests_states_user[$sort_key];

                foreach ($final_tests_states_course as $final_tests_state) {
                    $learning_objectives[$final_tests_state->getLocftestCrsObjId()] = array(
                        'txt' => $final_tests_state->getLocftestLearnObjectiveTitle(),
                        'obj_id' => $sort_arr['obj_id'],
                        'objective_id' => $sort_arr['objective_id'],
                        'default' => true,
                        'score' => $sort_arr['score'],
                        'width' => 'auto',
                        'weight' => $sort_arr['weight'],
                        'suggested' => $sort_arr['suggested'],
                    );
                }
            }
        }
        return $learning_objectives;
    }

    /**
     * @param int $user_id
     * @param int $course_obj_id
     * @return array
     */
    private static function sortByScore(int $user_id, int $course_obj_id, array $weights): array
    {
        $scores = NewLearningObjectiveScores::getData($user_id, $course_obj_id);
        $suggs = getLearnSuggs::getData($user_id, $course_obj_id);

        $sorting = [];

        foreach ($scores as $score) {

            $fine = 1;
            /**
             * @var NewLearningObjectiveScore $score
             */
            if (key_exists('weight_fine_' . $score->getObjectiveId(), $weights)) {
                $fine = $weights['weight_fine_' . $score->getObjectiveId()];
            }

            $suggested = false;
            foreach ($suggs as $sugg) {
                /**
                 * @var getLearnSugg $sugg
                 */

                if ($score->getObjectiveId() == $sugg->getSuggObjectiveId()) {

                    $weight_rough = self::getWeightRough(
                        (int) $score->getCourseObjId(),
                        (int) $score->getObjectiveId(),
                        $user_id
                    );

                    if ($weight_rough > 0) {
                        $suggested = true;
                        break;
                    }
                }
            }
            $sorting[$score->getObjectiveId()] = [
                'title' => $score->getTitle(),
                'score' => $score->getScore(),
                'obj_id' => $score->getCourseObjId(),
                'objective_id' => $score->getObjectiveId(),
                'weight' => $fine,
                'suggested' => $suggested
            ];
        }
        return $sorting;
    }

    /**
     * @param int $course_id
     * @param int $learning_objective_id
     * @param int $user_id
     * @return int|string
     */
    private static function getWeightRough(
        int $course_id,
        int $learning_objective_id,
        int $user_id
    ) {
        global $DIC;

        $calculation = new CalculateScoresAndSuggestions(
            $DIC->database(),
            new ConfigProvider(),
            new Log()
        );


        $course = new LearningObjectiveCourse(new ilObjCourse($course_id, false));
        $learning_objective = $calculation->getLearningObjective($course, $learning_objective_id);

        $user = new User(new ilObjUser($user_id));
        $config = new CourseConfigProvider($course);
        $study_program_query = new StudyProgramQuery($config);
        $study_program = $study_program_query->getByUser($user);

        return $config->getWeightRough($learning_objective, $study_program);
    }
}
