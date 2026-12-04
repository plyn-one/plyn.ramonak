<?php
declare(strict_types=1);

namespace Ramonak\Search;

/** What turns texts into vectors of their meaning, one per text, all of one length, for the search by meaning. */
interface Embedder
{
    /**
     * @param list<string> $texts
     * @param int $timeout seconds to wait at most
     * @return list<list<float>>
     */
    public function embed(array $texts, int $timeout = 30): array;

    /** The model, which a cached vector of a query is kept under: a vector of another model means nothing. */
    public function model(): string;
}
