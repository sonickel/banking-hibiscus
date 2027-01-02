<?php

declare(strict_types=1);

namespace App\Hibiscus;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception as DBALException;
use Doctrine\DBAL\ParameterType;

/**
 * Liest Konten und Umsätze aus dem Schema "hibiscus".
 *
 * Die Verbindung nutzt einen Datenbank-Benutzer mit reinem SELECT-Recht. Diese Klasse
 * schreibt nie und enthält bewusst keine Zahlungsfunktionen.
 */
final class HibiscusReader
{
    /** Hibiscus: Konto.FLAG_DISABLED */
    private const KONTO_FLAG_DISABLED = 1;
    /** Hibiscus: Umsatz.FLAG_NOTBOOKED (vorgemerkt) */
    public const UMSATZ_FLAG_NOTBOOKED = 2;

    public const PAGE_SIZE = 1000;

    /** Darlehen und Bausparverträge (FinTS-Kontoart 40–49, 70–79) zählen nicht als Einnahmen/Ausgaben. */
    private const NOT_LOAN = '(k.acctype IS NULL OR NOT (k.acctype BETWEEN 40 AND 49 OR k.acctype BETWEEN 70 AND 79))';

    public function __construct(
        private readonly Connection $connection,
        private readonly ?AccountNames $names = null,
    ) {
    }

    /** Eigenen Anzeigenamen einsetzen; der Name aus Hibiscus bleibt als hibiscus_name erhalten. */
    private function rename(array $row, string $idKey, string $nameKey): array
    {
        $alias = $this->names?->all()[(int) ($row[$idKey] ?? 0)] ?? null;
        if (null !== $alias) {
            $row['hibiscus_name'] = $row[$nameKey] ?? null;
            $row[$nameKey] = $alias;
        }

        return $row;
    }

    public function isAvailable(): bool
    {
        try {
            $this->connection->executeQuery('SELECT 1 FROM konto LIMIT 1');

            return true;
        } catch (DBALException) {
            return false;
        }
    }

    /** @return list<array<string, mixed>> */
    public function accounts(): array
    {
        $rows = $this->connection->fetchAllAssociative(
            'SELECT id, bezeichnung, name, kontonummer, blz, iban, bic, waehrung, kategorie,
                    saldo, saldo_datum, saldo_available, flags, acctype
               FROM konto
              WHERE flags IS NULL OR (flags & :disabled) = 0
           ORDER BY kategorie, bezeichnung, id',
            ['disabled' => self::KONTO_FLAG_DISABLED],
        );

        return array_map(fn (array $r) => $this->rename($r, 'id', 'bezeichnung'), $rows);
    }

    /** @return array<int, int> Anzahl Umsätze je Konto-ID */
    public function transactionCounts(): array
    {
        $counts = [];
        foreach ($this->connection->fetchAllAssociative('SELECT konto_id, COUNT(*) AS cnt FROM umsatz GROUP BY konto_id') as $row) {
            $counts[(int) $row['konto_id']] = (int) $row['cnt'];
        }

        return $counts;
    }

    /** @return array{income: float, expense: float, count: int} */
    public function monthSummary(\DateTimeImmutable $month): array
    {
        $from = $month->modify('first day of this month')->format('Y-m-d');
        $to = $month->modify('last day of this month')->format('Y-m-d');
        $row = $this->connection->fetchAssociative(
            'SELECT COALESCE(SUM(CASE WHEN u.betrag > 0 THEN u.betrag END), 0) AS income,
                    COALESCE(SUM(CASE WHEN u.betrag < 0 THEN u.betrag END), 0) AS expense,
                    COUNT(*) AS cnt
               FROM umsatz u JOIN konto k ON k.id = u.konto_id
              WHERE u.datum BETWEEN :from AND :to
                AND (u.flags IS NULL OR (u.flags & :notbooked) = 0)
                AND '.self::NOT_LOAN,
            ['from' => $from, 'to' => $to, 'notbooked' => self::UMSATZ_FLAG_NOTBOOKED],
        );

        return [
            'income' => (float) ($row['income'] ?? 0),
            'expense' => (float) ($row['expense'] ?? 0),
            'count' => (int) ($row['cnt'] ?? 0),
        ];
    }

    /**
     * @return array{items: list<array<string, mixed>>, total: int, page: int, pages: int, income: float, expense: float}
     */
    public function searchTransactions(TransactionQuery $query): array
    {
        $qb = $this->connection->createQueryBuilder()
            ->from('umsatz', 'u')
            ->innerJoin('u', 'konto', 'k', 'k.id = u.konto_id');

        if (null !== $query->search && '' !== $query->search) {
            // Jedes Wort muss irgendwo vorkommen (Verwendungszweck, Name, IBAN, Kommentar, Art)
            foreach (TransactionQuery::words($query->search) as $i => $word) {
                $param = 'w'.$i;
                $receiptIds = $query->wordIds[$i] ?? [];
                $text = sprintf(
                    '(u.zweck LIKE :%1$s OR u.zweck2 LIKE :%1$s OR u.zweck3 LIKE :%1$s OR u.empfaenger_name LIKE :%1$s
                      OR u.empfaenger_konto LIKE :%1$s OR u.kommentar LIKE :%1$s OR u.art LIKE :%1$s%2$s)',
                    $param,
                    [] === $receiptIds ? '' : ' OR u.id IN (:'.$param.'ids)',
                );
                if ([] !== $receiptIds) {
                    $qb->setParameter($param.'ids', $receiptIds, ArrayParameterType::INTEGER);
                }
                // Beträge: "44,90", "-44,90", ">100", "100-200" (siehe AmountTerm)
                $amount = AmountTerm::parse($word);
                if (null === $amount) {
                    $qb->andWhere($text)->setParameter($param, '%'.addcslashes($word, '%_\\').'%');
                    continue;
                }
                $cond = [];
                if (null !== $amount->min) {
                    $cond[] = 'ABS(u.betrag) >= :'.$param.'min';
                    $qb->setParameter($param.'min', $amount->min - 0.005);
                }
                if (null !== $amount->max) {
                    $cond[] = 'ABS(u.betrag) <= :'.$param.'max';
                    $qb->setParameter($param.'max', $amount->max + 0.005);
                }
                if (0 !== $amount->sign) {
                    $cond[] = $amount->sign > 0 ? 'u.betrag > 0' : 'u.betrag < 0';
                }
                $where = '('.implode(' AND ', $cond).')';
                if ($amount->alsoText) {
                    $where = '('.$where.' OR '.$text.')';
                    $qb->setParameter($param, '%'.addcslashes($word, '%_\\').'%');
                }
                $qb->andWhere($where);
            }
        }
        if (null !== $query->onlyIds) {
            if ([] === $query->onlyIds) {
                $qb->andWhere('1 = 0');
            } else {
                $qb->andWhere('u.id IN (:only)')->setParameter('only', $query->onlyIds, ArrayParameterType::INTEGER);
            }
        }
        if (null !== $query->excludeIds && [] !== $query->excludeIds) {
            $qb->andWhere('u.id NOT IN (:exclude)')->setParameter('exclude', $query->excludeIds, ArrayParameterType::INTEGER);
        }
        if ($query->excludeLoans) {
            $qb->andWhere(self::NOT_LOAN);
        }
        if (null !== $query->accountId) {
            $qb->andWhere('u.konto_id = :konto')->setParameter('konto', $query->accountId, ParameterType::INTEGER);
        }
        if (null !== $query->from) {
            $qb->andWhere('u.datum >= :from')->setParameter('from', $query->from->format('Y-m-d'));
        }
        if (null !== $query->to) {
            $qb->andWhere('u.datum <= :to')->setParameter('to', $query->to->format('Y-m-d'));
        }
        if ('in' === $query->direction) {
            $qb->andWhere('u.betrag > 0');
        } elseif ('out' === $query->direction) {
            $qb->andWhere('u.betrag < 0');
        }

        // Zu- und Abgänge je Tag für den Verlauf über der Liste
        $daily = (clone $qb)->select(
            'u.datum AS d',
            'COALESCE(SUM(CASE WHEN u.betrag > 0 THEN u.betrag END), 0) AS income',
            'COALESCE(SUM(CASE WHEN u.betrag < 0 THEN u.betrag END), 0) AS expense',
        )->groupBy('u.datum')->orderBy('u.datum', 'ASC')->executeQuery()->fetchAllAssociative();
        $sums = (clone $qb)->select(
            'COUNT(*) AS cnt',
            'COALESCE(SUM(CASE WHEN u.betrag > 0 THEN u.betrag END), 0) AS income',
            'COALESCE(SUM(CASE WHEN u.betrag < 0 THEN u.betrag END), 0) AS expense',
        )->executeQuery()->fetchAssociative() ?: [];
        $total = (int) ($sums['cnt'] ?? 0);
        $pages = max(1, (int) ceil($total / self::PAGE_SIZE));
        $page = min(max(1, $query->page), $pages);

        $items = $qb
            ->select('u.id', 'u.konto_id', 'u.datum', 'u.valuta', 'u.betrag', 'u.saldo', 'u.empfaenger_name',
                'u.empfaenger_konto', 'u.zweck', 'u.zweck2', 'u.zweck3', 'u.art', 'u.kommentar', 'u.flags',
                'k.bezeichnung AS konto_bezeichnung', 'k.name AS konto_name', 'k.waehrung')
            ->orderBy(TransactionQuery::SORTS[$query->sort], 'asc' === $query->dir ? 'ASC' : 'DESC')
            ->addOrderBy('u.datum', 'asc' === $query->dir ? 'ASC' : 'DESC')
            ->addOrderBy('u.id', 'asc' === $query->dir ? 'ASC' : 'DESC')
            ->setFirstResult(($page - 1) * self::PAGE_SIZE)
            ->setMaxResults(self::PAGE_SIZE)
            ->executeQuery()
            ->fetchAllAssociative();
        foreach ($items as &$item) {
            $item['zweck_full'] = self::joinPurpose($item);
            $item = $this->rename($item, 'konto_id', 'konto_bezeichnung');
        }
        unset($item);

        return [
            'items' => $items, 'total' => $total, 'page' => $page, 'pages' => $pages,
            'income' => (float) ($sums['income'] ?? 0), 'expense' => (float) ($sums['expense'] ?? 0),
            'daily' => array_map(static fn (array $r) => ['income' => (float) $r['income'], 'expense' => (float) $r['expense']],
                array_column($daily, null, 'd')),
        ];
    }

    /**
     * Summe der gebuchten Umsätze je Konto und Tag (ohne Vormerkungen, die nicht im Saldo stecken), für den Verlauf des Kontostands.
     *
     * @param list<int> $accountIds
     *
     * @return array<int, array<string, float>> Konto-ID => [Y-m-d => Summe], älteste zuerst
     */
    public function dailyChanges(array $accountIds): array
    {
        if ([] === $accountIds) {
            return [];
        }
        $out = [];
        foreach ($this->connection->fetchAllAssociative(
            'SELECT konto_id, datum, SUM(betrag) AS summe FROM umsatz
              WHERE konto_id IN (:ids) AND (flags IS NULL OR (flags & :notbooked) = 0)
           GROUP BY konto_id, datum ORDER BY datum',
            ['ids' => $accountIds, 'notbooked' => self::UMSATZ_FLAG_NOTBOOKED],
            ['ids' => ArrayParameterType::INTEGER],
        ) as $r) {
            $out[(int) $r['konto_id']][substr((string) $r['datum'], 0, 10)] = (float) $r['summe'];
        }

        return $out;
    }

    /**
     * Ein Umsatz mit allen Hibiscus-Feldern und den Daten des Kontos (für den Detailbereich).
     *
     * @return array<string, mixed>|null
     */
    public function transaction(int $id): ?array
    {
        $row = $this->connection->fetchAssociative(
            'SELECT u.*, k.bezeichnung AS konto_bezeichnung, k.name AS konto_name, k.iban AS konto_iban,
                    k.kontonummer AS konto_nummer, k.blz AS konto_blz, k.bic AS konto_bic, k.waehrung, k.acctype AS konto_acctype,
                    t.name AS kategorie
               FROM umsatz u
               JOIN konto k ON k.id = u.konto_id
          LEFT JOIN umsatztyp t ON t.id = u.umsatztyp_id
              WHERE u.id = :id',
            ['id' => $id],
            ['id' => ParameterType::INTEGER],
        );
        if (false === $row) {
            return null;
        }
        $row['zweck_full'] = self::joinPurpose($row);

        return $this->rename($row, 'konto_id', 'konto_bezeichnung');
    }

    /** @return list<array<string, mixed>> alle Umsätze mit den Feldern, die Regeln brauchen */
    public function transactionsForRules(): array
    {
        $rows = $this->connection->fetchAllAssociative(
            'SELECT id, empfaenger_name, empfaenger_konto, zweck, zweck2, zweck3, art, betrag FROM umsatz',
        );
        foreach ($rows as &$row) {
            $row['zweck_full'] = self::joinPurpose($row);
        }

        return $rows;
    }

    /** Ändert sich, sobald Umsätze dazukommen oder sich ändern (für die Regel-Auswertung). */
    public function transactionsFingerprint(): string
    {
        return (string) json_encode($this->connection->fetchNumeric('SELECT COUNT(*), COALESCE(MAX(id), 0), COALESCE(SUM(CRC32(CONCAT_WS(\'|\', id, empfaenger_name, empfaenger_konto, zweck, betrag))), 0) FROM umsatz'));
    }

    /**
     * IBANs der eigenen Konten: Darlehen/Bausparverträge (FinTS-Kontoart 40–49, 70–79) getrennt,
     * denn Zahlungen dorthin sind Kreditraten bzw. Sparen, keine reinen Umbuchungen.
     *
     * @return array{transfer: list<string>, loan: list<string>, saving: list<string>}
     */
    public function ownIbans(): array
    {
        $out = ['transfer' => [], 'loan' => [], 'saving' => []];
        foreach ($this->connection->fetchAllAssociative("SELECT iban, acctype FROM konto WHERE iban IS NOT NULL AND iban <> ''") as $k) {
            $type = (int) $k['acctype'];
            $key = $type >= 40 && $type < 50 ? 'loan' : ($type >= 70 && $type < 80 ? 'saving' : 'transfer');
            $out[$key][] = (string) $k['iban'];
        }

        return $out;
    }

    /**
     * Abbuchungen von normalen Konten ab einem Datum, deren Empfänger oder Zweck den Text enthält (z. B. Bausparraten).
     *
     * @return list<array{datum: string, betrag: float}>
     */
    public function debitsMatching(string $text, string $since): array
    {
        $like = '%'.addcslashes($text, '%_\\').'%';

        return array_map(static fn (array $r) => ['datum' => (string) $r['datum'], 'betrag' => (float) $r['betrag']],
            $this->connection->fetchAllAssociative(
                'SELECT u.datum, u.betrag FROM umsatz u JOIN konto k ON k.id = u.konto_id
                 WHERE u.betrag < 0 AND u.datum > ? AND '.self::NOT_LOAN.'
                   AND (u.empfaenger_name LIKE ? OR u.zweck LIKE ? OR u.zweck2 LIKE ? OR u.zweck3 LIKE ?) ORDER BY u.datum, u.id',
                [$since, $like, $like, $like, $like],
            ));
    }

    /**
     * Alle Buchungen eines Kontos, älteste zuerst (für die Darlehenserkennung).
     *
     * @return list<array{datum: string, betrag: float, zweck: string}>
     */
    public function bookingsOnAccount(int $kontoId): array
    {
        return array_map(static fn (array $r) => ['datum' => (string) $r['datum'], 'betrag' => (float) $r['betrag'], 'zweck' => self::joinPurpose($r)],
            $this->connection->fetchAllAssociative(
                'SELECT datum, betrag, zweck, zweck2, zweck3 FROM umsatz WHERE konto_id = ? ORDER BY datum, id',
                [$kontoId], [ParameterType::INTEGER],
            ));
    }

    /**
     * Gutschriften auf einem Konto (bei Darlehenskonten: Raten und Sondertilgungen).
     *
     * @return list<array{id: int, datum: string, betrag: float, zweck: string}>
     */
    public function creditsOnAccount(int $kontoId): array
    {
        return array_map(static fn (array $r) => ['id' => (int) $r['id'], 'datum' => (string) $r['datum'], 'betrag' => (float) $r['betrag'],
            'zweck' => self::joinPurpose($r)],
            $this->connection->fetchAllAssociative(
                'SELECT id, datum, betrag, zweck, zweck2, zweck3 FROM umsatz WHERE konto_id = ? AND betrag > 0 ORDER BY datum, id',
                [$kontoId], [ParameterType::INTEGER],
            ));
    }

    /**
     * Gebuchte Umsätze ab einem Datum auf normalen Konten (ohne Darlehen/Bausparen), für die Prognose.
     *
     * @return list<array{id: int, konto_id: int, datum: string, betrag: float, empfaenger_name: ?string, empfaenger_konto: ?string, zweck_full: string}>
     */
    public function transactionsSince(\DateTimeImmutable $from): array
    {
        $rows = $this->connection->fetchAllAssociative(
            'SELECT u.id, u.konto_id, u.datum, u.betrag, u.empfaenger_name, u.empfaenger_konto, u.zweck, u.zweck2, u.zweck3, u.art, k.waehrung
               FROM umsatz u JOIN konto k ON k.id = u.konto_id
              WHERE u.datum >= :from AND (u.flags IS NULL OR (u.flags & :notbooked) = 0)
                AND (k.flags IS NULL OR (k.flags & :disabled) = 0) AND '.self::NOT_LOAN.'
           ORDER BY u.datum, u.id',
            ['from' => $from->format('Y-m-d'), 'notbooked' => self::UMSATZ_FLAG_NOTBOOKED, 'disabled' => self::KONTO_FLAG_DISABLED],
        );

        return array_map(static fn (array $r) => [
            'id' => (int) $r['id'], 'konto_id' => (int) $r['konto_id'], 'datum' => (string) $r['datum'], 'betrag' => (float) $r['betrag'],
            'empfaenger_name' => $r['empfaenger_name'], 'empfaenger_konto' => $r['empfaenger_konto'], 'zweck_full' => self::joinPurpose($r),
            'art' => $r['art'], 'waehrung' => $r['waehrung'] ?: 'EUR',
        ], $rows);
    }

    /**
     * Umsätze nach ID, für die Töpfe.
     *
     * @param list<int> $ids
     *
     * @return array<int, array{datum: string, betrag: float, empfaenger_name: ?string, art: ?string, zweck_full: string, pending: bool}>
     */
    public function transactionsByIds(array $ids): array
    {
        if ([] === $ids) {
            return [];
        }
        $out = [];
        foreach ($this->connection->fetchAllAssociative(
            'SELECT id, datum, betrag, empfaenger_name, art, zweck, zweck2, zweck3, flags FROM umsatz WHERE id IN (?)',
            [$ids], [ArrayParameterType::INTEGER],
        ) as $r) {
            $out[(int) $r['id']] = ['datum' => substr((string) $r['datum'], 0, 10), 'betrag' => (float) $r['betrag'], 'empfaenger_name' => $r['empfaenger_name'],
                'art' => $r['art'], 'zweck_full' => self::joinPurpose($r), 'pending' => 0 !== ((int) $r['flags'] & self::UMSATZ_FLAG_NOTBOOKED)];
        }

        return $out;
    }

    /**
     * Gebuchte Umsätze in Euro mit genau einem dieser Beträge (Vorzeichen zählt), ohne Darlehen/Bausparen.
     *
     * @param list<float> $amounts
     *
     * @return list<array{id: int, datum: string, betrag: float, empfaenger_name: ?string, art: ?string}>
     */
    public function transactionsWithAmounts(array $amounts): array
    {
        if ([] === $amounts) {
            return [];
        }

        return array_map(static fn (array $r) => ['id' => (int) $r['id'], 'datum' => substr((string) $r['datum'], 0, 10), 'betrag' => (float) $r['betrag'],
            'empfaenger_name' => $r['empfaenger_name'], 'art' => $r['art']],
            $this->connection->fetchAllAssociative(
                'SELECT u.id, u.datum, u.betrag, u.empfaenger_name, u.art FROM umsatz u JOIN konto k ON k.id = u.konto_id
                  WHERE ROUND(u.betrag * 100) IN (:cents) AND (u.flags IS NULL OR (u.flags & :notbooked) = 0)
                    AND COALESCE(k.waehrung, \'EUR\') = \'EUR\' AND '.self::NOT_LOAN.' ORDER BY u.datum, u.id',
                ['cents' => array_map(static fn (float $a) => (int) round($a * 100), $amounts), 'notbooked' => self::UMSATZ_FLAG_NOTBOOKED],
                ['cents' => ArrayParameterType::INTEGER],
            ));
    }

    public function maxTransactionId(): int
    {
        return (int) $this->connection->fetchOne('SELECT COALESCE(MAX(id), 0) FROM umsatz');
    }

    /** @return list<array<string, mixed>> Umsätze, die nach einer ID dazugekommen sind (neueste zuerst, höchstens 200) */
    public function transactionsAfterId(int $id): array
    {
        $rows = $this->connection->fetchAllAssociative(
            'SELECT u.id, u.konto_id, u.datum, u.betrag, u.empfaenger_name, u.zweck, u.zweck2, u.zweck3, u.art, k.bezeichnung AS konto_bezeichnung, k.name AS konto_name, k.waehrung
               FROM umsatz u JOIN konto k ON k.id = u.konto_id
              WHERE u.id > ? AND (k.flags IS NULL OR (k.flags & ?) = 0)
           ORDER BY u.datum DESC, u.id DESC LIMIT 200',
            [$id, self::KONTO_FLAG_DISABLED],
        );

        return array_map(fn (array $r) => $this->rename($r + ['zweck_full' => self::joinPurpose($r)], 'konto_id', 'konto_bezeichnung'), $rows);
    }

    /** @return list<array<string, mixed>> */
    public function latestTransactions(int $limit = 8): array
    {
        return \array_slice($this->searchTransactions(new TransactionQuery(excludeLoans: true))['items'], 0, $limit);
    }

    /**
     * Letzter Abruf je Konto aus dem Hibiscus-Protokoll: Zeitpunkt, Erfolg und Meldung.
     * Daran erkennt die Übersicht z. B., dass eine TAN nötig ist.
     *
     * @return array<int, array{datum: string, ok: bool, kommentar: string}>
     */
    public function lastSyncByAccount(): array
    {
        $rows = $this->connection->fetchAllAssociative(
            'SELECT p.konto_id, p.datum, p.typ, p.kommentar
               FROM protokoll p
               JOIN (SELECT konto_id, MAX(id) AS max_id FROM protokoll WHERE typ IN (1, 2) GROUP BY konto_id) last
                 ON last.max_id = p.id',
        );
        $out = [];
        foreach ($rows as $row) {
            $out[(int) $row['konto_id']] = [
                'datum' => (string) $row['datum'],
                'ok' => 1 === (int) $row['typ'],
                'kommentar' => mb_substr((string) $row['kommentar'], 0, 300),
            ];
        }

        return $out;
    }

    /**
     * Setzt den Verwendungszweck aus den Hibiscus-Feldern zusammen. Hibiscus bricht lange Texte
     * hart nach 27 bzw. 35 Zeichen um, auch mitten im Wort; dort wird ohne Leerzeichen angefügt.
     *
     * @param array<string, mixed> $row
     */
    public static function joinPurpose(array $row): string
    {
        $parts = [$row['zweck'] ?? null, $row['zweck2'] ?? null];
        foreach (preg_split('/\R/', (string) ($row['zweck3'] ?? '')) ?: [] as $line) {
            $parts[] = $line;
        }
        $text = '';
        $prev = '';
        foreach ($parts as $part) {
            if (!\is_string($part) || '' === trim($part)) {
                continue;
            }
            $glue = '' === $text || \in_array(mb_strlen($prev), [27, 35], true) ? '' : ' ';
            $text .= $glue.$part;
            $prev = $part;
        }

        return trim((string) preg_replace('/\s+/u', ' ', $text));
    }
}
