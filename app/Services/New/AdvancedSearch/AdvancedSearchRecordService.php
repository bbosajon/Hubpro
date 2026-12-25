<?php

namespace App\Services\New\AdvancedSearch;

use App\Contracts\AdvancedSearchValueResolver;
use App\Enums\BusinessModule;
use App\Models\AdvancedSearchRecord;
use App\Services\BaseService;
use App\Traits\SearchTextTrait;
use Carbon\CarbonInterface;
use Closure;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Arr;
use Normalizer;
use PDO;

class AdvancedSearchRecordService extends BaseService
{
    use SearchTextTrait;

    public const CANDIDATE_LIMIT_PER_TYPE = 40;

    public const INDEX_VERSION = 4;

    public const LOWEST_TITLE_RANK = 3;

    public const SHARED_SELLER_ID = 0;

    public const DEFAULT_VENDOR_SCAN_ROW_LIMIT = 5000;

    private const CANDIDATE_COLUMNS = ['record_type', 'record_id', 'business_module', 'title', 'reference'];

    private const RANKED_ROW_COLUMNS = ['id', 'record_type', 'title'];

    private const MYSQL_PDO_DRIVER = 'mysql';

    private const REFERENCE_RANK = -1;

    private const EXACT_TITLE_RANK = 0;

    private const TITLE_PREFIX_RANK = 1;

    private const TITLE_CONTAINS_EVERY_WORD_RANK = 2;

    private const CODE_TERM_RANK = self::EXACT_TITLE_RANK;

    private const PHONE_SUFFIX_TERM_RANK = self::TITLE_PREFIX_RANK;

    public const SHARED_FULLTEXT_COLUMN = 'shared_text';

    public const FULLTEXT_COLUMNS = [
        'products' => 'products_text',
        'orders' => 'orders_text',
        'reviews' => 'reviews_text',
        'customers' => 'customers_text',
        'refund_requests' => 'refund_requests_text',
        'auction_entry_fee_payments' => 'auction_entry_fee_payments_text',
        'wallet_transactions' => 'wallet_transactions_text',
    ];

    private const FULLTEXT_MATCH_CONDITION = 'MATCH(%s) AGAINST(? IN BOOLEAN MODE)';

    private const LOOKUP_TERM_ROWS_ALIAS = 'lookup_term_rows';

    private const SEARCH_TEXT_WORDS_CONDITION = "CONCAT(' ', search_text, ' ') LIKE ?";

    private const FULLTEXT_REQUIRED_OPERATOR = '+';

    private const FULLTEXT_PREFIX_OPERATOR = '*';

    private const MATCH_WORD_SEPARATOR = ' ';

    private const LOOKUP_TERM_ROW_LIMIT = 1000;

    private const MATCH_TEXT_COLUMN = 'match_text';

    private const SHARED_TITLE_ROWS_ALIAS = 'shared_title_rows';

    private const SCOPE_ROWS_ALIAS = 'scope_rows';

    private const MATCH_TOKEN_SEPARATOR_PATTERN = '/[^\p{L}\p{N}\p{M}_]+/u';

    private const COMBINING_DIACRITIC_PATTERN = '/[\x{0300}-\x{036F}]/u';

    private const OPTIMIZE_TABLE_STATEMENT = 'OPTIMIZE TABLE ';

    private const TITLE_LENGTH = 191;

    private const REFERENCE_LENGTH = 191;

    private const PAGE_RECORD_ID_SEPARATOR = '|';

    private const SEARCH_TEXT_LENGTH = 10000;

    private const UPSERT_CHUNK_SIZE = 500;

    private const FULLTEXT_DRIVER = 'fulltext';

    private const FULLTEXT_WORD_PATTERN = '/^[\p{L}\p{N}\p{M}]+$/u';

    private const REFERENCE_PATTERN = '/^[^\s]*\p{N}[^\s]*$/u';

    private const UPDATED_COLUMNS = ['business_module', 'seller_id', 'title', 'search_text', 'reference', 'updated_at'];

    public function __construct(AdvancedSearchRecord $advancedSearchRecord)
    {
        parent::__construct($advancedSearchRecord);
    }

    public function getList(
        ?string $searchValue = null,
        int|string $dataLimit = DEFAULT_DATA_LIMIT,
        ?int $page = null,
        array $relations = [],
        array $withCount = [],
        array $filters = [],
        ?string $sortBy = null,
    ): Collection|LengthAwarePaginator {
        $query = $this->query()
            ->with($relations)
            ->withCount($withCount)
            ->when($searchValue, fn (Builder $builder) => $builder->where('title', 'like', $this->escapeLikeWildcards($searchValue).'%'))
            ->orderBy('id');

        $this->applyFilters($query, $filters);

        return $dataLimit === 'all'
            ? $query->get()
            : $query->paginate(perPage: (int) $dataLimit, page: $page)
                ->appends($this->listQueryString($searchValue, $sortBy, $filters));
    }

    public function getMatchingRecords(
        string $keyword,
        array $recordTypes,
        ?int $sellerId = null,
        array $unownedRecordTypes = [],
        int $limitPerType = self::CANDIDATE_LIMIT_PER_TYPE,
        bool $isTokenIndexReady = false,
        array $sharedRecordTypes = [],
        ?int $vendorScanRowLimit = null,
    ): array {
        $keyword = $this->normalizeText(text: $keyword);
        $recordTypes = array_values(array_unique($recordTypes));

        if ($keyword === '' || $recordTypes === []) {
            return [];
        }

        $isSellerScan = $this->isSellerScanServed(
            keyword: $keyword,
            recordTypes: $recordTypes,
            sellerId: $sellerId,
            unownedRecordTypes: $unownedRecordTypes,
            sharedRecordTypes: $sharedRecordTypes,
            vendorScanRowLimit: $vendorScanRowLimit,
        );
        $ranks = $this->getBestRanks(
            rankedRows: $this->streamBestRankedRows(
                queries: [
                    fn (): QueryBuilder => $this->titlePrefixCandidateQuery(
                        keyword: $keyword,
                        recordTypes: $recordTypes,
                        sellerId: $sellerId,
                        unownedRecordTypes: $unownedRecordTypes,
                        sharedRecordTypes: $sharedRecordTypes,
                        limitPerType: $limitPerType,
                        isSellerScan: $isSellerScan,
                    ),
                    fn (array $keptRows): ?QueryBuilder => $this->remainingCandidateQuery(
                        keyword: $keyword,
                        recordTypes: $recordTypes,
                        containsRecordTypes: $this->getRecordTypesBelowLimit(recordTypes: $recordTypes, keptRows: $keptRows, limitPerType: $limitPerType),
                        sellerId: $sellerId,
                        unownedRecordTypes: $unownedRecordTypes,
                        sharedRecordTypes: $sharedRecordTypes,
                        isTokenIndexReady: $isTokenIndexReady,
                        isSellerScan: $isSellerScan,
                    ),
                ],
                limitPerType: $limitPerType,
                wordStartWords: $isSellerScan ? $this->getFulltextWords(words: $this->getContainsWords(keyword: $keyword)) : [],
            ),
            limitPerType: $limitPerType,
        );

        if ($ranks === []) {
            return [];
        }

        $rows = $this->query()->toBase()->whereIn('id', array_keys($ranks))->get(['id', ...self::CANDIDATE_COLUMNS])->keyBy('id');
        $candidates = [];

        foreach ($ranks as $rowId => $rank) {
            $row = $rows->get($rowId);

            if ($row !== null) {
                $candidates[] = [
                    'record_type' => (string) $row->record_type,
                    'record_id' => (int) $row->record_id,
                    'business_module' => (string) $row->business_module,
                    'title' => (string) $row->title,
                    'reference' => $row->reference === null ? null : (string) $row->reference,
                    'title_rank' => $rank,
                    'is_page_title' => $row->reference !== null && (int) $row->record_id === $this->getPageRecordId(uri: (string) $row->reference, heading: null),
                ];
            }
        }

        return $candidates;
    }

    public function isCurrentIndexVersion(mixed $storedVersion): bool
    {
        return is_numeric($storedVersion) && (int) $storedVersion === self::INDEX_VERSION;
    }

    public function optimizeFulltextIndex(): bool
    {
        $connection = $this->model->getConnection();

        if ($connection->transactionLevel() > 0) {
            return false;
        }

        $connection->statement(self::OPTIMIZE_TABLE_STATEMENT.$connection->getQueryGrammar()->wrapTable($this->model->getTable()));

        return true;
    }

    public function makePageRecord(string $recordType, string $uri, string $title, ?string $heading, string $businessModule, array $searchValues): array
    {
        $text = $heading ?? $title;

        return [
            'record_type' => $recordType,
            'record_id' => $this->getPageRecordId(uri: $uri, heading: $heading),
            'business_module' => $businessModule,
            'seller_id' => null,
            'title' => mb_substr($text, 0, self::TITLE_LENGTH),
            'search_text' => $this->buildSearchText(values: [$text, ...$searchValues], tokens: [], maxLength: self::SEARCH_TEXT_LENGTH),
            'reference' => mb_substr($uri, 0, self::REFERENCE_LENGTH),
            'updated_at' => now(),
        ];
    }

    public function getPageTitles(string $recordType, array $uris): array
    {
        if ($uris === []) {
            return [];
        }

        return $this->query()
            ->where('record_type', $recordType)
            ->whereIn('record_id', array_map(fn (string $uri): int => $this->getPageRecordId(uri: $uri, heading: null), $uris))
            ->pluck('title', 'reference')
            ->all();
    }

    public function makeRecord(array $definition, Model $model, array $translatedValues = [], array $resolvedValues = []): array
    {
        $title = $this->readAttributes(model: $model, paths: (array) $definition['title']);
        $codes = [
            ...$this->readValues(model: $model, paths: (array) ($definition[AdvancedSearchValueResolver::CODES] ?? [])),
            ...$this->getResolvedValues(resolvedValues: $resolvedValues, kind: AdvancedSearchValueResolver::CODES),
        ];
        $phones = [
            ...$this->readValues(model: $model, paths: (array) ($definition[AdvancedSearchValueResolver::PHONES] ?? [])),
            ...$this->getResolvedValues(resolvedValues: $resolvedValues, kind: AdvancedSearchValueResolver::PHONES),
        ];
        $searchValues = [
            $title,
            ...array_map(fn (string $path): string => $this->readAttributes(model: $model, paths: [$path]), (array) ($definition['search'] ?? [])),
            ...$translatedValues,
            ...$this->getResolvedValues(resolvedValues: $resolvedValues, kind: AdvancedSearchValueResolver::SEARCH),
            ...$codes,
            ...$phones,
        ];
        $reference = isset($definition['reference']) ? $this->normalizeText(text: (string) data_get($model, $definition['reference'])) : '';
        $sellerId = isset($definition['seller']) ? ($definition['seller'])($model) : null;

        return [
            'record_type' => (string) $definition['type'],
            'record_id' => (int) $model->getKey(),
            'business_module' => $this->resolveBusinessModule(definition: $definition, model: $model),
            'seller_id' => $sellerId === null ? null : (int) $sellerId,
            'title' => mb_substr($this->normalizeText(text: $title), 0, self::TITLE_LENGTH),
            'search_text' => $this->buildSearchText(
                values: $searchValues,
                tokens: [
                    ...($reference === '' ? [] : $this->getReferenceTokens(reference: $reference)),
                    ...$this->getCodeTokens(codes: $codes),
                    ...$this->getPhoneTokens(phones: $phones),
                ],
                maxLength: self::SEARCH_TEXT_LENGTH,
            ),
            'reference' => $reference === '' ? null : mb_substr($reference, 0, self::REFERENCE_LENGTH),
            'updated_at' => now(),
        ];
    }

    public function upsertRecords(array $records): void
    {
        foreach (array_chunk($records, self::UPSERT_CHUNK_SIZE) as $chunk) {
            $this->query()->toBase()->upsert($chunk, ['record_type', 'record_id'], self::UPDATED_COLUMNS);
        }
    }

    public function exists(array $params): bool
    {
        $query = $this->query();

        $this->applyFilters($query, $params);

        return $query->exists();
    }

    public function deleteStaleRecords(string $recordType, CarbonInterface $indexedSince): int
    {
        return $this->query()
            ->where('record_type', $recordType)
            ->where(fn (Builder $stale) => $stale->whereNull('updated_at')->orWhere('updated_at', '<', $indexedSince))
            ->delete();
    }

    public function deleteBy(array $params): int
    {
        $query = $this->query();

        $this->applyFilters($query, $params);

        return $query->delete();
    }

    private function getPageRecordId(string $uri, ?string $heading): int
    {
        return crc32($heading === null ? $uri : $uri.self::PAGE_RECORD_ID_SEPARATOR.mb_strtolower($heading));
    }

    private function streamBestRankedRows(array $queries, int $limitPerType, array $wordStartWords): array
    {
        $keptRows = [];
        $keptCountByTypeAndRank = [];
        $foldedWords = array_map(fn (string $word): string => $this->foldMatchText(text: $word), $wordStartWords);
        $keepRow = function (object $row) use (&$keptRows, &$keptCountByTypeAndRank, $limitPerType, $foldedWords): void {
            if (isset($row->{self::MATCH_TEXT_COLUMN}) && ! $this->isStartingEveryWord(text: (string) $row->{self::MATCH_TEXT_COLUMN}, foldedWords: $foldedWords)) {
                return;
            }

            $rowId = (int) $row->id;
            $rank = (int) $row->title_rank;
            $recordType = (string) $row->record_type;
            $keptRank = $keptRows[$rowId]['rank'] ?? null;

            if (($keptRank !== null && $keptRank <= $rank) || ($keptCountByTypeAndRank[$recordType][$rank] ?? 0) >= $limitPerType) {
                return;
            }

            if ($keptRank !== null) {
                $keptCountByTypeAndRank[$recordType][$keptRank]--;
            }

            $keptRows[$rowId] = ['id' => $rowId, 'record_type' => $recordType, 'title' => (string) $row->title, 'rank' => $rank];
            $keptCountByTypeAndRank[$recordType][$rank] = ($keptCountByTypeAndRank[$recordType][$rank] ?? 0) + 1;
        };

        foreach ($queries as $buildQuery) {
            $query = $buildQuery($keptRows);

            if ($query !== null) {
                $this->eachStreamedRow(query: $query, callback: $keepRow);
            }
        }

        return $keptRows;
    }

    private function getRecordTypesBelowLimit(array $recordTypes, array $keptRows, int $limitPerType): array
    {
        $keptCountByType = array_count_values(array_column($keptRows, 'record_type'));

        return array_values(array_filter($recordTypes, fn (string $recordType): bool => ($keptCountByType[$recordType] ?? 0) < $limitPerType));
    }

    private function getBestRanks(array $rankedRows, int $limitPerType): array
    {
        usort($rankedRows, fn (array $first, array $second): int => $this->compareRankedRows(first: $first, second: $second));

        $ranks = [];
        $keptCountByType = [];

        foreach ($rankedRows as $rankedRow) {
            if (($keptCountByType[$rankedRow['record_type']] ?? 0) < $limitPerType) {
                $ranks[$rankedRow['id']] = $rankedRow['rank'];
                $keptCountByType[$rankedRow['record_type']] = ($keptCountByType[$rankedRow['record_type']] ?? 0) + 1;
            }
        }

        return $ranks;
    }

    private function compareRankedRows(array $first, array $second): int
    {
        return $first['rank'] <=> $second['rank']
            ?: strcmp($first['title'], $second['title'])
            ?: $first['id'] <=> $second['id'];
    }

    private function eachStreamedRow(QueryBuilder $query, Closure $callback): void
    {
        $pdo = $query->getConnection()->getReadPdo();
        $canStream = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === self::MYSQL_PDO_DRIVER;
        $wasBuffered = $canStream && (bool) $pdo->getAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY);

        if ($canStream) {
            $pdo->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, false);
        }

        try {
            foreach ($query->cursor() as $row) {
                $callback($row);
            }
        } finally {
            if ($canStream) {
                $pdo->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, $wasBuffered);
            }
        }
    }

    private function titlePrefixCandidateQuery(
        string $keyword,
        array $recordTypes,
        ?int $sellerId,
        array $unownedRecordTypes,
        array $sharedRecordTypes,
        int $limitPerType,
        bool $isSellerScan,
    ): QueryBuilder {
        $ownedRecordTypes = $this->getOwnedRecordTypes(recordTypes: $recordTypes, sellerId: $sellerId, unownedRecordTypes: $unownedRecordTypes);
        $parts = array_map(
            fn (string $recordType): QueryBuilder => $this->titlePrefixQuery(
                keyword: $keyword,
                recordType: $recordType,
                sellerId: in_array($recordType, $ownedRecordTypes, true) ? $sellerId : null,
                limitPerType: $limitPerType,
                hasSharedRows: in_array($recordType, $sharedRecordTypes, true),
                isSellerScan: $isSellerScan,
            ),
            $recordTypes,
        );

        return $this->unionAllParts(parts: $parts);
    }

    private function remainingCandidateQuery(
        string $keyword,
        array $recordTypes,
        array $containsRecordTypes,
        ?int $sellerId,
        array $unownedRecordTypes,
        array $sharedRecordTypes,
        bool $isTokenIndexReady,
        bool $isSellerScan,
    ): ?QueryBuilder {
        $parts = [];
        $containsQuery = $containsRecordTypes === [] ? null : $this->containsQuery(
            keyword: $keyword,
            recordTypes: $containsRecordTypes,
            sellerId: $sellerId,
            unownedRecordTypes: $unownedRecordTypes,
            sharedRecordTypes: $sharedRecordTypes,
            isSellerScan: $isSellerScan,
        );

        if ($containsQuery !== null) {
            $parts[] = $containsQuery;
        }

        if (preg_match(self::REFERENCE_PATTERN, $keyword) === 1) {
            $parts[] = $this->typeQuery(recordTypes: $recordTypes, sellerId: $sellerId, unownedRecordTypes: $unownedRecordTypes, sharedRecordTypes: $sharedRecordTypes)
                ->select(self::RANKED_ROW_COLUMNS)
                ->selectRaw(self::REFERENCE_RANK.' AS title_rank')
                ->when($isSellerScan, fn (Builder $referenceRows) => $referenceRows->selectRaw($this->emptyMatchTextColumn()))
                ->where('reference', $keyword)
                ->toBase();
        }

        if ($isTokenIndexReady) {
            array_push($parts, ...$this->lookupTermQueries(
                keyword: $keyword,
                recordTypes: $recordTypes,
                sellerId: $sellerId,
                unownedRecordTypes: $unownedRecordTypes,
                sharedRecordTypes: $sharedRecordTypes,
                isSellerScan: $isSellerScan,
            ));
        }

        return $parts === [] ? null : $this->unionAllParts(parts: $parts);
    }

    private function unionAllParts(array $parts): QueryBuilder
    {
        $query = array_shift($parts);

        foreach ($parts as $part) {
            $query->unionAll($part);
        }

        return $query;
    }

    private function titlePrefixQuery(string $keyword, string $recordType, ?int $sellerId, int $limitPerType, bool $hasSharedRows, bool $isSellerScan): QueryBuilder
    {
        if ($sellerId === null || ! $hasSharedRows) {
            return $this->sellerTitlePrefixQuery(keyword: $keyword, recordType: $recordType, sellerId: $sellerId, limitPerType: $limitPerType)
                ->when($isSellerScan, fn (QueryBuilder $titleRows) => $titleRows->selectRaw($this->emptyMatchTextColumn()));
        }

        $ownAndSharedRows = $this->sellerTitlePrefixQuery(keyword: $keyword, recordType: $recordType, sellerId: $sellerId, limitPerType: $limitPerType)
            ->addSelect('seller_id')
            ->unionAll($this->sellerTitlePrefixQuery(keyword: $keyword, recordType: $recordType, sellerId: self::SHARED_SELLER_ID, limitPerType: $limitPerType)->addSelect('seller_id'));

        return $this->query()->toBase()->newQuery()
            ->fromSub($ownAndSharedRows, self::SHARED_TITLE_ROWS_ALIAS)
            ->select([...self::RANKED_ROW_COLUMNS, 'title_rank'])
            ->when($isSellerScan, fn (QueryBuilder $titleRows) => $titleRows->selectRaw($this->emptyMatchTextColumn()))
            ->orderBy('title')
            ->orderBy('seller_id')
            ->orderBy('id')
            ->limit($limitPerType);
    }

    private function sellerTitlePrefixQuery(string $keyword, string $recordType, ?int $sellerId, int $limitPerType): QueryBuilder
    {
        return $this->query()
            ->select(self::RANKED_ROW_COLUMNS)
            ->selectRaw('CASE WHEN title = ? THEN '.self::EXACT_TITLE_RANK.' ELSE '.self::TITLE_PREFIX_RANK.' END AS title_rank', [$keyword])
            ->where('record_type', $recordType)
            ->where('title', 'like', $this->escapeLikeWildcards($keyword).'%')
            ->when($sellerId !== null, fn (Builder $sellerRows) => $sellerRows->where('seller_id', $sellerId))
            ->orderBy('title')
            ->orderBy('seller_id')
            ->orderBy('id')
            ->limit($limitPerType)
            ->toBase();
    }

    private function lookupTermQueries(string $keyword, array $recordTypes, ?int $sellerId, array $unownedRecordTypes, array $sharedRecordTypes, bool $isSellerScan): array
    {
        $queries = [];

        foreach ($this->getKeywordLookupTerms(keyword: $keyword) as $termType => $term) {
            $isPhoneSuffix = $termType === self::TERM_PHONE_SUFFIX;
            $parts = [];

            foreach ($this->getFulltextColumnGroups(recordTypes: $recordTypes) as $column => $groupRecordTypes) {
                $query = $this->typeQuery(recordTypes: $groupRecordTypes, sellerId: $sellerId, unownedRecordTypes: $unownedRecordTypes, sharedRecordTypes: $sharedRecordTypes)
                    ->select(self::RANKED_ROW_COLUMNS)
                    ->selectRaw(($isPhoneSuffix ? self::PHONE_SUFFIX_TERM_RANK : self::CODE_TERM_RANK).' AS title_rank')
                    ->when($isSellerScan, fn (Builder $termRows) => $termRows->selectRaw($this->emptyMatchTextColumn()));

                if ($this->isFulltextDriver()) {
                    $query->whereRaw($this->fulltextMatchCondition(column: $column), [
                        self::FULLTEXT_REQUIRED_OPERATOR.$term.($isPhoneSuffix ? self::FULLTEXT_PREFIX_OPERATOR : '')
                            .$this->getOwnerMatchTerm(column: $column, recordTypes: $groupRecordTypes, sellerId: $sellerId, unownedRecordTypes: $unownedRecordTypes, sharedRecordTypes: $sharedRecordTypes),
                    ]);
                } else {
                    $query->whereRaw(self::SEARCH_TEXT_WORDS_CONDITION, [
                        '%'.self::MATCH_WORD_SEPARATOR.$this->escapeLikeWildcards($term).($isPhoneSuffix ? '%' : self::MATCH_WORD_SEPARATOR.'%'),
                    ]);
                }

                $parts[] = $query->limit(self::LOOKUP_TERM_ROW_LIMIT)->toBase();
            }

            $queries[] = count($parts) === 1
                ? $parts[0]
                : $this->query()->toBase()->newQuery()->fromSub($this->unionAllParts(parts: $parts), self::LOOKUP_TERM_ROWS_ALIAS)->limit(self::LOOKUP_TERM_ROW_LIMIT);
        }

        return $queries;
    }

    private function getFulltextColumnGroups(array $recordTypes): array
    {
        if (! $this->isFulltextDriver()) {
            return [self::SHARED_FULLTEXT_COLUMN => $recordTypes];
        }

        $groups = [];

        foreach ($recordTypes as $recordType) {
            $groups[self::FULLTEXT_COLUMNS[$recordType] ?? self::SHARED_FULLTEXT_COLUMN][] = $recordType;
        }

        return $groups;
    }

    private function getOwnerMatchTerm(string $column, array $recordTypes, ?int $sellerId, array $unownedRecordTypes, array $sharedRecordTypes): string
    {
        $ownedRecordTypes = $this->getOwnedRecordTypes(recordTypes: $recordTypes, sellerId: $sellerId, unownedRecordTypes: $unownedRecordTypes);

        if ($column === self::SHARED_FULLTEXT_COLUMN || $ownedRecordTypes === [] || count($recordTypes) !== 1) {
            return '';
        }

        $sellerMarkers = array_intersect($ownedRecordTypes, $sharedRecordTypes) === []
            ? self::SELLER_MARKER.$sellerId
            : '('.self::SELLER_MARKER.$sellerId.self::MATCH_WORD_SEPARATOR.self::SELLER_MARKER.self::SHARED_SELLER_ID.')';

        return self::MATCH_WORD_SEPARATOR.self::FULLTEXT_REQUIRED_OPERATOR.$sellerMarkers;
    }

    private function fulltextMatchCondition(string $column): string
    {
        return sprintf(self::FULLTEXT_MATCH_CONDITION, $column);
    }

    private function getOwnedRecordTypes(array $recordTypes, ?int $sellerId, array $unownedRecordTypes): array
    {
        return $sellerId === null ? [] : array_values(array_diff($recordTypes, $unownedRecordTypes));
    }

    private function typeQuery(array $recordTypes, ?int $sellerId, array $unownedRecordTypes, array $sharedRecordTypes): Builder
    {
        $ownedRecordTypes = $this->getOwnedRecordTypes(recordTypes: $recordTypes, sellerId: $sellerId, unownedRecordTypes: $unownedRecordTypes);
        $openRecordTypes = array_values(array_diff($recordTypes, $ownedRecordTypes));
        $sharedOwnedRecordTypes = array_values(array_intersect($ownedRecordTypes, $sharedRecordTypes));
        $exclusiveRecordTypes = array_values(array_diff($ownedRecordTypes, $sharedOwnedRecordTypes));

        return $this->query()->where(fn (Builder $scope) => $scope
            ->when($openRecordTypes !== [], fn (Builder $open) => $open->whereIn('record_type', $openRecordTypes))
            ->when($exclusiveRecordTypes !== [], fn (Builder $owned) => $owned->orWhere(fn (Builder $sellerRows) => $sellerRows
                ->whereIn('record_type', $exclusiveRecordTypes)
                ->where('seller_id', $sellerId)))
            ->when($sharedOwnedRecordTypes !== [], fn (Builder $owned) => $owned->orWhere(fn (Builder $sellerRows) => $sellerRows
                ->whereIn('record_type', $sharedOwnedRecordTypes)
                ->whereIn('seller_id', [$sellerId, self::SHARED_SELLER_ID]))));
    }

    private function containsQuery(string $keyword, array $recordTypes, ?int $sellerId, array $unownedRecordTypes, array $sharedRecordTypes, bool $isSellerScan): ?QueryBuilder
    {
        $words = $this->getContainsWords(keyword: $keyword);

        if ($words === [] || ! $this->isKeywordMatchSearchable(words: $words)) {
            return null;
        }

        $titleContainsEveryWord = implode(' AND ', array_fill(0, count($words), 'title LIKE ?'));
        $columnGroups = $isSellerScan ? [self::SHARED_FULLTEXT_COLUMN => $recordTypes] : $this->getFulltextColumnGroups(recordTypes: $recordTypes);
        $parts = [];

        foreach ($columnGroups as $column => $groupRecordTypes) {
            $query = $this->typeQuery(recordTypes: $groupRecordTypes, sellerId: $sellerId, unownedRecordTypes: $unownedRecordTypes, sharedRecordTypes: $sharedRecordTypes)
                ->select(self::RANKED_ROW_COLUMNS)
                ->selectRaw(
                    'CASE WHEN '.$titleContainsEveryWord.' THEN '.self::TITLE_CONTAINS_EVERY_WORD_RANK.' ELSE '.self::LOWEST_TITLE_RANK.' END AS title_rank',
                    array_map(fn (string $word): string => '%'.$this->escapeLikeWildcards($word).'%', $words),
                )
                ->where('title', 'not like', $this->escapeLikeWildcards($keyword).'%');

            if ($isSellerScan) {
                $query->selectRaw('search_text AS '.self::MATCH_TEXT_COLUMN);
                $this->applySubstringMatch(query: $query, words: $words);
            } else {
                $this->applyKeywordMatch(
                    query: $query,
                    words: $words,
                    column: $column,
                    ownerMatchTerm: $this->getOwnerMatchTerm(column: $column, recordTypes: $groupRecordTypes, sellerId: $sellerId, unownedRecordTypes: $unownedRecordTypes, sharedRecordTypes: $sharedRecordTypes),
                );
            }

            $parts[] = $query->toBase();
        }

        return $this->unionAllParts(parts: $parts);
    }

    private function isSellerScanServed(
        string $keyword,
        array $recordTypes,
        ?int $sellerId,
        array $unownedRecordTypes,
        array $sharedRecordTypes,
        ?int $vendorScanRowLimit,
    ): bool {
        if ($sellerId === null || $vendorScanRowLimit === null || $vendorScanRowLimit < 1 || ! $this->isFulltextDriver()) {
            return false;
        }

        $words = $this->getContainsWords(keyword: $keyword);

        if ($words === [] || ! $this->isKeywordMatchSearchable(words: $words)) {
            return false;
        }

        $scopeRows = $this->typeQuery(recordTypes: $recordTypes, sellerId: $sellerId, unownedRecordTypes: $unownedRecordTypes, sharedRecordTypes: $sharedRecordTypes)
            ->toBase()
            ->selectRaw('1')
            ->limit($vendorScanRowLimit + 1);

        return $this->query()->toBase()->newQuery()->fromSub($scopeRows, self::SCOPE_ROWS_ALIAS)->count() <= $vendorScanRowLimit;
    }

    private function emptyMatchTextColumn(): string
    {
        return 'NULL AS '.self::MATCH_TEXT_COLUMN;
    }

    private function applySubstringMatch(Builder $query, array $words): void
    {
        foreach ($words as $word) {
            $query->where('search_text', 'like', '%'.$this->escapeLikeWildcards($word).'%');
        }
    }

    private function isStartingEveryWord(string $text, array $foldedWords): bool
    {
        $maxTokenLength = $this->getFulltextMaxTokenSize();
        $indexedTokens = array_filter(
            preg_split(self::MATCH_TOKEN_SEPARATOR_PATTERN, $text, flags: PREG_SPLIT_NO_EMPTY) ?: [],
            fn (string $token): bool => mb_strlen($token) <= $maxTokenLength,
        );
        $foldedText = self::MATCH_WORD_SEPARATOR.$this->foldMatchText(text: implode(self::MATCH_WORD_SEPARATOR, $indexedTokens));

        foreach ($foldedWords as $foldedWord) {
            if (! str_contains($foldedText, self::MATCH_WORD_SEPARATOR.$foldedWord)) {
                return false;
            }
        }

        return true;
    }

    private function foldMatchText(string $text): string
    {
        $decomposedText = class_exists(Normalizer::class) ? Normalizer::normalize($text, Normalizer::FORM_KD) : $text;

        return mb_strtolower(preg_replace(self::COMBINING_DIACRITIC_PATTERN, '', is_string($decomposedText) ? $decomposedText : $text) ?? $text);
    }

    private function getContainsWords(string $keyword): array
    {
        $words = preg_split('/\s+/u', $keyword, flags: PREG_SPLIT_NO_EMPTY) ?: [];

        return array_values(array_filter($words, fn (string $word): bool => ! $this->isReservedMarkerWord(word: $word)));
    }

    private function isFulltextDriver(): bool
    {
        return config('search.driver', self::FULLTEXT_DRIVER) === self::FULLTEXT_DRIVER;
    }

    private function getFulltextWords(array $words): array
    {
        return array_values(array_filter($words, fn (string $word): bool => $this->isFulltextServableWord(word: $word)));
    }

    private function isKeywordMatchSearchable(array $words): bool
    {
        return ! $this->isFulltextDriver() || $this->getFulltextWords(words: $words) !== [];
    }

    private function applyKeywordMatch(Builder $query, array $words, string $column, string $ownerMatchTerm): void
    {
        $fulltextWords = $this->isFulltextDriver() ? $this->getFulltextWords(words: $words) : [];

        if ($fulltextWords !== []) {
            $query->whereRaw($this->fulltextMatchCondition(column: $column), [implode(
                self::MATCH_WORD_SEPARATOR,
                array_map(fn (string $word): string => self::FULLTEXT_REQUIRED_OPERATOR.$word.self::FULLTEXT_PREFIX_OPERATOR, $fulltextWords),
            ).$ownerMatchTerm]);
        }

        foreach (array_diff($words, $fulltextWords) as $word) {
            $query->where('search_text', 'like', '%'.$this->escapeLikeWildcards($word).'%');
        }
    }

    private function isFulltextServableWord(string $word): bool
    {
        $length = mb_strlen($word);

        if ($length < $this->getFulltextMinTokenSize()
            || $length > $this->getFulltextMaxTokenSize()
            || preg_match(self::FULLTEXT_WORD_PATTERN, $word) !== 1) {
            return false;
        }

        foreach ((array) config('search.fulltext_stopwords') as $stopword) {
            if (str_starts_with((string) $stopword, $word)) {
                return false;
            }
        }

        return true;
    }

    private function resolveBusinessModule(array $definition, Model $model): string
    {
        if (isset($definition['business_module_value'])) {
            return (string) $definition['business_module_value'];
        }

        $businessModule = isset($definition['business_module']) ? (string) data_get($model, $definition['business_module']) : '';

        return $businessModule === '' ? BusinessModule::COMMON : $businessModule;
    }

    private function readAttributes(Model $model, array $paths): string
    {
        return trim(implode(' ', array_map(fn (string $path): string => trim((string) data_get($model, $path)), $paths)));
    }

    private function readValues(Model $model, array $paths): array
    {
        $values = [];

        foreach ($paths as $path) {
            foreach (Arr::flatten([data_get($model, $path)]) as $value) {
                if (is_scalar($value) && trim((string) $value) !== '') {
                    $values[] = trim((string) $value);
                }
            }
        }

        return $values;
    }

    private function getResolvedValues(array $resolvedValues, string $kind): array
    {
        return array_values(array_filter(
            array_map(fn (mixed $value): string => is_scalar($value) ? trim((string) $value) : '', (array) ($resolvedValues[$kind] ?? [])),
            fn (string $value): bool => $value !== '',
        ));
    }
}
