<?php

namespace App\Domain\Proofs;

/**
 * Pembaca isi gambar bukti transaksi. Implementasi produksi: ClaudeProofReader.
 * Hasil: array sesuai ClaudeProofReader::schema() + 'model'.
 */
interface ProofReader
{
    public function available(): bool;

    public function name(): string;

    /**
     * @param  array{business: string, today: string}  $context
     * @param  int  $pass  1 = pembacaan utama, 2 = pembacaan kedua yang independen (untuk dicocokkan)
     */
    public function read(string $jpeg, array $context, int $pass = 1): array;
}
