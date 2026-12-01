<?php

class ParticipationCertificateHelper
{
    public const string SESSION_GROUP_KEYWORD_CONFIG_KEY = 'session_group_keyword';

    public const string SESSION_GROUP_KEYWORD_DEFAULT = 'Teilnahmebescheinigung-Sitzungen';

    /** @var array<int, int[]> ref_id => session group ref_ids, per request */
    private static array $session_group_ref_ids = [];

    /**
     * An empty keyword means there is no session group.
     */
    public static function getSessionGroupKeyword(): string
    {
        return trim((string) ilParticipationCertificateConfig::getConfig(
            self::SESSION_GROUP_KEYWORD_CONFIG_KEY,
            0,
            ilParticipationCertificateConfig::CONFIG_SET_TYPE_GLOBAL,
            ilParticipationCertificateConfig::CONFIG_VALUE_TYPE_OTHER,
            self::SESSION_GROUP_KEYWORD_DEFAULT
        ));
    }

    /**
     * Groups next to the object whose LOM keywords contain the session group keyword.
     *
     * @return int[]
     */
    public static function getSessionGroupRefIds(int $ref_id): array
    {
        return self::$session_group_ref_ids[$ref_id] ??= self::findSessionGroupRefIds($ref_id);
    }

    /**
     * @return int[]
     */
    private static function findSessionGroupRefIds(int $ref_id): array
    {
        global $DIC;

        $keyword = mb_strtolower(self::getSessionGroupKeyword());
        if ($keyword === '') {
            return [];
        }

        $tree = $DIC->repositoryTree();
        $lom = $DIC->learningObjectMetadata();
        $keywords_path = $lom->paths()->keywords();

        $group_ref_ids = [];
        foreach ($tree->getChildsByType((int) $tree->getParentId($ref_id), 'grp') as $group) {
            $obj_id = (int) $group['obj_id'];
            $reader = $lom->read($obj_id, $obj_id, 'grp', $keywords_path);
            foreach ($reader->allData($keywords_path) as $data) {
                if (mb_strtolower(trim($data->value())) === $keyword) {
                    $group_ref_ids[] = (int) $group['child'];
                    break;
                }
            }
        }

        return $group_ref_ids;
    }

    /**
     * IASS and sessions are read from the object itself and the session groups next to it.
     *
     * @return int[]
     */
    public static function getSourceRefIds(int $ref_id): array
    {
        return array_values(array_unique([$ref_id, ...self::getSessionGroupRefIds($ref_id)]));
    }

    /**
     * @param int|int[] $ref_ids
     * @return array tree rows of the sessions directly below the given objects
     */
    public static function getSessions(int|array $ref_ids): array
    {
        global $DIC;

        $sessions = [];
        foreach ((array) $ref_ids as $ref_id) {
            foreach ($DIC->repositoryTree()->getChildsByType((int) $ref_id, 'sess') as $session) {
                $sessions[(int) $session['child']] = $session;
            }
        }

        return array_values($sessions);
    }

    /**
     * ilEventParticipants reads all participants of its session, so it is created once per session.
     *
     * @param array $sessions as returned by getSessions()
     * @return array<int, int> usr_id => attended sessions
     */
    public static function countAttendedSessions(array $sessions, array $usr_ids): array
    {
        $usr_ids = array_map('intval', $usr_ids);
        $attended = array_fill_keys($usr_ids, 0);

        foreach ($sessions as $session) {
            $event_participants = new ilEventParticipants((int) $session['obj_id']);
            foreach ($usr_ids as $usr_id) {
                if ($event_participants->hasParticipated($usr_id)) {
                    $attended[$usr_id]++;
                }
            }
        }

        return $attended;
    }
}
