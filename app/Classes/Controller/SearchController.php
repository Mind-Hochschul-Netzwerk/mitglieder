<?php
declare(strict_types=1);

namespace App\Controller;

use App\Model\User;
use App\Repository\UserRepository;
use App\Service\Ldap;
use Hengeb\Db\Db;
use Hengeb\Router\Attribute\QueryValue;
use Hengeb\Router\Attribute\RequireLogin;
use Hengeb\Router\Attribute\Route;
use Symfony\Component\HttpFoundation\Response;

enum FilterOp: string {
    case Contains = 'contains';
    case ContainsWord = 'containsWord';
    case NotContains = 'notContains';
    case StartsWith = 'startsWith';
    case EndsWith = 'endsWith';
    case Equal = 'eq';
    case GreaterOrEqual =  'ge';
    case LessOrEqual = 'le';
    case Between = 'between';
    case isTrue = 'true';
    case isFalse = 'false';
}

class SearchController extends Controller {
    public function __construct(
        private UserRepository $userRepository,
        private Db $db,
        private Ldap $ldap,
    ) {}

    private array $filterValues = [];

    // Felder mit |s bzw |s* nur mit sichtbarkeit
    const felder = [
        'username',
        'id',
        'vorname',
        'nachname',
        'mensa_nr|s',
        'strasse|s',
        'adresszusatz|s',
        'plz|sichtbarkeit_plz_ort',
        'ort|sichtbarkeit_plz_ort',
        'land|s',
        'strasse2',
        'adresszusatz2',
        'plz2',
        'ort2',
        'land2',
        'homepage',
        'sprachen',
        'hobbys',
        'interessen',
        'studienort|s',
        'studienfach|s',
        'unityp|s',
        'schwerpunkt|s',
        'nebenfach|s',
        'abschluss|s',
        'zweitstudium|s',
        'ehrenamt|s',
        'stipendien|s',
        'auslandsaufenthalte|s',
        'praktika|s',
        'beruf|s',
        'fruehere_taetigkeiten',
    ];

    #[
        Route('GET /'),
        Route('GET /search'),
        RequireLogin
    ]
    public function search(#[QueryValue] string $fullName = '', #[QueryValue] string $location = '', #[QueryValue] string $any = ''): Response {
        if ($this->request->query->count() === 0) {
            return $this->render('SearchController/search');
        }

        // handle the "any" filter
        $anyIds = null;
        if ($any) {
            $this->setTemplateVariable('any', $any);

            $filters = [];
            foreach (preg_split('/[\.;, ]/', $any) as $k=>$part) {
                if ($part === '') {
                    continue;
                }
                $this->addFilterValue("any$k", $part);
                $filters[] = [
                    [
                        'telefon',
                        'mensa_nr',
                        'titel',
                        'vorname',
                        'nachname',
                        'sprachen',
                        'hobbys',
                        'interessen',
                        'stipendien',
                        'auslandsaufenthalte',
                        'praktika',
                        'beruf',
                        'fruehere_taetigkeiten',
                        'id',
                        'studienfach',
                        'nebenfach'
                    ],
                    FilterOp::Contains,
                    "any$k"
                ];
            }

            $dbIds = $this->getDbIds($filters, $this->filterValues);
            $ldapIds = $this->getLdapIds($filters, $this->filterValues);

            $anyIds = match (null) {
                $dbIds => $ldapIds,
                $ldapIds => $dbIds,
                default => array_unique([...$dbIds, ...$ldapIds]),
            };
        }

        // reset filters after the handling of the "any" filter
        $filters = [];
        $this->filterValues = [];

        if ($fullName) {
            $this->setTemplateVariable('fullName', $fullName);

            foreach (preg_split('/[\.;, ]/', $fullName) as $k=>$part) {
                if ($part === '') {
                    continue;
                }
                $this->addFilterValue("fullName$k", $part);
                $filters[] = [['titel', 'vorname', 'nachname'], FilterOp::StartsWith, "fullName$k"];
            }
        }

        if ($location) {
            $this->setTemplateVariable('location', $location);
            $this->addFilterValue("location", $location);

            if (preg_match('/^[0-9]+$/', $location)) {
                $filters[] = [['plz', 'plz2'], FilterOp::StartsWith, 'location'];
            } elseif (preg_match('/^([0-9]+)\s*\-\s*([0-9]+)$/', $location)) {
                $filters[] = [['plz', 'plz2'], FilterOp::Between, 'location'];
            } else {
                $filters[] = [['ort', 'ort2', 'land', 'land2'], FilterOp::Contains, 'location'];
            }
        }

        for ($i = 0; $i < 5;$i++) {
            $key = $this->request->query->getString("key$i");
            if ($key === 'none' || !$key) {
                break;
            }
            if (in_array($key, ['resignation', 'emailInvalid', 'db_modified'], true) && !$this->currentUser->hasRole('mvread')) {
                throw new \Hengeb\Router\Exception\AccessDeniedException();
            }

            $op = $this->request->query->getEnum("op$i", FilterOp::class);
            $value = $this->request->query->getString("value$i");

            $this->addFilterValue("value$i", $value);

            $filters[] = [[$key], $op, "value$i"];

            $this->setTemplateVariable("key$i", $key);
            $this->setTemplateVariable("op$i", $op->value);
            $this->setTemplateVariable("value$i", $value);
        }

        $dbIds = $this->getDbIds($filters, $this->filterValues);
        $ldapIds = $this->getLdapIds($filters, $this->filterValues);

        // now we have $anyIds (from the "any" filter), $dbIds and $ldapIds. Let's combine them.
        $ids = null;
        // array_intersect behält die Reihenfolge der ersten Liste bei.
        $sets = $fullName ? [$dbIds, $anyIds, $ldapIds] : [$anyIds, $dbIds, $ldapIds];
        foreach ($sets as $current) {
            if ($ids === null) {
                $ids = $current;
            } elseif ($current !== null) {
                $ids = array_intersect($ids, $current);
            }
        }

        // show a maximum of 50 results
        $ids ??= [];
        $this->setTemplateVariable('resultCount', count($ids));
        $ids = array_slice($ids, 0, 50);

        return $this->showResults($ids);
    }

    // operators for which we can tell in PHP whether a single mail value matches
    // (needed to decide if an email-filter match came from the org address)
    const EMAIL_SPLITTABLE_OPS = [FilterOp::Equal, FilterOp::Contains, FilterOp::StartsWith, FilterOp::EndsWith];

    /**
     * @return array|null (null if no filter is an LDAP filter)
     */
    function getLdapIds(array $filters, array $values): ?array
    {
        $query = '';
        $resultSets = [];

        foreach ($filters as [$fields, $op, $valueName]) {
            $field = $fields[0]; // TODO multi
            if ($field === 'email') {
                // the org email is always public, so it needs its own visibility handling
                // instead of the blanket sichtbarkeit_email check in generateFilterSql()
                $resultSets[] = $this->getEmailMatchIds($op, $values[$valueName]);
            } elseif ($field === 'emailInvalid') {
                if ($op === FilterOp::isTrue) {
                    $query .= '(mail=*.invalid)';
                } elseif ($op === FilterOp::isFalse) {
                    $query .= '(!(mail=*.invalid))';
                } else {
                    throw new \Exception('invalid filter operator for emailInvalid');
                }

            }
        }

        if ($query) {
            $resultSets[] = $this->ldap->getUserIdsByQuery($query);
        }

        if (!$resultSets) {
            return null;
        }

        $ids = array_shift($resultSets);
        foreach ($resultSets as $set) {
            $ids = array_intersect($ids, $set);
        }
        return $ids;
    }

    /**
     * Finds member IDs whose mail attribute matches the given filter, restricted so that a
     * match against the (optionally hidden) personal address only counts for members who
     * made it visible; a match against the (always public) org address always counts.
     *
     * @return int[]
     */
    private function getEmailMatchIds(FilterOp $op, string $searchValue): array
    {
        $matches = $this->ldap->findMailMatches($this->generateLdapQuery('mail', $op, $searchValue));

        if ($this->currentUser->hasRole('mvread')) {
            return array_column($matches, 'id');
        }

        $viaOrgEmail = [];
        $needsVisibilityCheck = [];
        foreach ($matches as $match) {
            if (in_array($op, self::EMAIL_SPLITTABLE_OPS, true)
                && $match['org'] !== null
                && $this->mailValueMatches($match['org'], $op, $searchValue)
            ) {
                $viaOrgEmail[] = $match['id'];
            } else {
                $needsVisibilityCheck[] = $match['id'];
            }
        }

        $visibleIds = $needsVisibilityCheck
            ? $this->db->query('SELECT id FROM mitglieder WHERE id IN (' . implode(',', array_map('intval', $needsVisibilityCheck)) . ') AND sichtbarkeit_email = true')->getColumn()
            : [];

        return [...$viaOrgEmail, ...$visibleIds];
    }

    private function mailValueMatches(string $haystack, FilterOp $op, string $needle): bool
    {
        $haystack = mb_strtolower($haystack);
        $needle = mb_strtolower($needle);
        return match ($op) {
            FilterOp::Equal => $haystack === $needle,
            FilterOp::Contains => str_contains($haystack, $needle),
            FilterOp::StartsWith => str_starts_with($haystack, $needle),
            FilterOp::EndsWith => str_ends_with($haystack, $needle),
            default => false,
        };
    }

    function generateLdapQuery(string $field, FilterOp $op, string $value): string
    {
        $value = ldap_escape($value);
        return match ($op) {
            FilterOp::Equal => "($field=$value)",
            FilterOp::Contains => "($field=*$value*)",
            FilterOp::StartsWith => "($field=$value*)",
            FilterOp::EndsWith => "($field=*$value)",
            FilterOp::NotContains => "(!($field=*$value*))",
            FilterOp::GreaterOrEqual => "($field>=$value)",
            FilterOp::LessOrEqual => "($field<=$value)",
            FilterOp::isTrue => "(!($field=))",
            FilterOp::isFalse => "($field=)",
            default => throw new \Exception('filter operator not implement for LDAP'),
        };
    }

    /**
     * @return array|null (null if no filter is an SQL filter)
     */
    function getDbIds(array $filters, array $values): ?array
    {
        $conditions = [];
        $nameMatches = [];
        foreach ($filters as [$fields, $op, $value]) {
            $conditions[] = $this->generateFilterSql($fields, $op, $value);
            if (in_array('vorname', $fields, true) && in_array('nachname', $fields, true)) {
                $nameMatches[] = "(vorname = :$value OR nachname = :$value)";
            }
        }
        $where = implode(' AND ', array_filter($conditions));

        if (!$where) {
            return null;
        }

        // Exakte Namenstreffer pro Suchwort zählen, bevor auf 50 Ergebnisse begrenzt wird.
        $order = 'nachname, vorname';
        if ($nameMatches) {
            $order = '(' . implode(' + ', $nameMatches) . ") DESC, $order";
        }
        $sql = "SELECT id FROM mitglieder WHERE $where ORDER BY $order";

        // remove unused keys from $values
        foreach ($values as $name=>$value) {
            if (!preg_match("/:$name\W/", $sql)) {
                unset($values[$name]);
            }
        }
        return $this->db->query($sql, $values)->getColumn();
    }

    private function addFilterValue(string $name, string $value): void
    {
        $this->filterValues[$name] = $value;
        $this->filterValues[$name . '_like'] = "%$value%";
        $this->filterValues[$name . '_start'] = "$value%";
        $this->filterValues[$name . '_end'] = "%$value";
        $this->filterValues[$name . '_word'] = '[[:<:]]' . preg_quote($value, '/') . '[[:>:]]';
        if (preg_match('/^([0-9]+)\s*\-\s*([0-9]+)$/', $value, $matches)) {
            [$min, $max] = array_map('trim', explode('-', $value));
            $this->filterValues[$name . '_min'] = $min;
            $this->filterValues[$name . '_max'] = $max;
        } else {
            $this->filterValues[$name . '_min'] = $value;
            $this->filterValues[$name . '_max'] = $value;
        }
        if (preg_match('/^(\d\d?)\.(\d\d?)\.((19|20)?\d\d)$/', $value, $matches)) {
            $this->filterValues[$name . '_date'] = $this->filterValues[$name . '_date_min'] = $this->filterValues[$name . '_date_max']
                = sprintf('%04d-%02d-%02d', self::fixYear($matches[3]), $matches[2], $matches[1]);
        } elseif (preg_match('/^((19|20)\d\d)$/', $value)) {
            $this->filterValues[$name . '_date'] = "$value-01-01";
            $this->filterValues[$name . '_date_min'] = "$value-01-01";
            $this->filterValues[$name . '_date_max'] = "$value-12-31";
        } elseif (preg_match('/^(\d\d?)\.(\d\d?)\.((19|20)?\d\d)\s*\-\s*(\d\d?)\.(\d\d?)\.((19|20)?\d\d)$/', $value, $matches)) {
            $this->filterValues[$name . '_date'] = 'invalid';
            $this->filterValues[$name . '_date_min'] = sprintf('%04d-%02d-%02d', self::fixYear($matches[3]), $matches[2], $matches[1]);
            $this->filterValues[$name . '_date_max'] = sprintf('%04d-%02d-%02d', self::fixYear($matches[7]), $matches[6], $matches[5]);
        } elseif (preg_match('/^((19|20)\d\d)\s*\-\s*((19|20)\d\d)$/', $value, $matches)) {
            $this->filterValues[$name . '_date'] = 'invalid';
            $this->filterValues[$name . '_date_min'] = "{$matches[1]}-01-01";
            $this->filterValues[$name . '_date_max'] = "{$matches[3]}-12-31";
        } else {
            $this->filterValues[$name . '_date'] = $this->filterValues[$name . '_date_min'] = $this->filterValues[$name . '_date_max'] = $value;
        }
    }

    /**
     * fix two digit years to four digit years
     */
    private static function fixYear(int|string $year): int
    {
        $year = (int)$year;
        if ($year < 100) {
            $year = 2000 + $year;
            if ($year > date('Y')) {
                $year -= 100;
            }
        }
        return $year;
    }

    private function generateFilterSql(array $fields, FilterOp $op, string $valueName): string
    {
        if (count($fields) > 1) {
            return '(' . implode(' OR ', array_filter(array_map(fn($field) => $this->generateFilterSql([$field], $op, $valueName), $fields))) . ')';
        }
        $field = $fields[0];

        $combinationLogic = match ($op) {
            FilterOp::NotContains, FilterOp::isFalse => ' AND ',
            default => ' OR ',
        };

        return match ($field) {
            // email is entirely handled in getEmailMatchIds(), including visibility
            'email' => '',
            'studienfach' => '(' . $this->generateSingleFilterExpression($field, $op, $valueName)
                    . $combinationLogic . $this->generateSingleFilterExpression('nebenfach', $op, $valueName) . ')',
            'aufnahmedatum', 'resignation', 'db_modified' => match ($op) {
                    FilterOp::Contains, FilterOp::ContainsWord, FilterOp::NotContains, FilterOp::StartsWith, FilterOp::EndsWith => $this->generateSingleFilterExpression("DATE_FORMAT($field, '%d.%m.%Y')", $op, $valueName),
                    FilterOp::Equal, FilterOp::GreaterOrEqual, FilterOp::LessOrEqual, FilterOp::Between, FilterOp::isTrue, FilterOp::isFalse => $this->generateSingleFilterExpression($field, $op, $valueName . '_date'),
                    default => throw new \OutOfBoundsException('op implemented: ' . $op->value),
                },
            'datenschutzverpflichtung' => $this->generateSingleFilterExpression('(
                    SELECT IF(user_agreements.action != "accept", NULL, agreements.version)
                    FROM user_agreements
                    INNER JOIN agreements ON agreements.id = user_agreements.agreement_id
                    WHERE agreements.name = "Datenschutzverpflichtung" AND user_agreements.user_id = mitglieder.id
                    ORDER BY user_agreements.id DESC
                    LIMIT 1
                )', $op, $valueName),
            'aufgabe' => '(' . implode($combinationLogic, [
                ...array_map(fn($item) => $this->generateSingleFilterExpression("IF($item[0]=TRUE, '$item[1]', '')", $op, $valueName),
                    array_map(null, array_keys(User::AUFGABEN), array_values(User::AUFGABEN)),
                ),
                $this->generateSingleFilterExpression('aufgabe_freitext', $op, $valueName),
            ]) . ')',
            // ISO 3166-1 alpha-2 code lookup: CASE land WHEN 'DE' THEN 'Deutschland' WHEN 'AT' THEN 'Österreich' ... ELSE land END
            'land', 'land2' => $this->generateSingleFilterExpression("(CASE $field " . implode(' ',
                    array_map(
                        fn($code, $name) => "WHEN '$code' THEN $name",
                        array_keys(UserController::COUNTRY_NAMES),
                        array_map($this->db->quote(...), UserController::COUNTRY_NAMES)
                    )
                ) . ' ELSE ' . $field . ' END)', $op, $valueName),
            'id', 'titel', 'vorname', 'nachname',
            'plz', 'plz2', 'ort', 'ort2',
            'telefon', 'mensa_nr', 'sprachen', 'hobbys', 'interessen',
            'stipendien', 'auslandsaufenthalte', 'praktika', 'beruf', 'fruehere_taetigkeiten',
                => $this->generateSingleFilterExpression($field, $op, $valueName),
            default => '',
        };
    }

    function generateSingleFilterExpression(string $field, FilterOp $op, string $valueName) {
        $sql = "$field " . match ($op) {
            FilterOp::Contains => "LIKE :{$valueName}_like",
            FilterOp::ContainsWord => "REGEXP :{$valueName}_word",
            FilterOp::NotContains => "NOT LIKE :{$valueName}_like",
            FilterOp::StartsWith => "LIKE :{$valueName}_start",
            FilterOp::EndsWith => "LIKE :{$valueName}_end",
            FilterOp::Equal => "= :$valueName",
            FilterOp::GreaterOrEqual => ">= :{$valueName}_min",
            FilterOp::LessOrEqual => "<= :{$valueName}_max",
            FilterOp::Between => ">= :{$valueName}_min AND $field <= :{$valueName}_max",
            FilterOp::isTrue => "IS NOT NULL AND $field != ''",
            FilterOp::isFalse => "IS NULL OR $field = ''",
            default => throw new \Exception('filter operator not implement for SQL'),
        };
        // handle protected fields
        if (!$this->currentUser->hasRole('mvread')) {
            if (in_array("$field|s", self::felder, true)) {
                $sql .= " AND sichtbarkeit_$field = true";
            } elseif ($field === 'plz' || $field === 'ort') {
                $sql .= " AND sichtbarkeit_plz_ort = true";
            }
        }
        return "($sql)";
    }

    private function showResults(array $ids): Response {
        // Alle Mitglieder laden
        $ergebnisse = [];
        $ids = array_unique($ids);
        foreach ($ids as $id) {
            $user = $this->userRepository->findOneById((int)$id);

            $orte = [];
            if ($user->get('ort') && $user->get('sichtbarkeit_plz_ort')) {
                $orte[] = $user->get('ort');
            }
            if ($user->get('ort2')) {
                $orte[] = $user->get('ort2');
            }

            // auszugebende Daten speichern und an Template übergeben
            $e = [
                'id' => $user->get('id'),
                'vorname' => $user->get('vorname'),
                'nachname' => $user->get('nachname'),
                'fullName' => $user->get('fullName'),
                'initials' => $user->initials,
                'username' => $user->get('username'),
                'orte' => implode(', ', $orte),
                'thumbnail' => $user->thumbnailUrl,
            ];

            $ergebnisse[] = $e;
        }

        return $this->render('SearchController/search', [
            'ergebnisse' => $ergebnisse,
        ]);
    }
}
