<?php

namespace App\Domain\Inventory;

use RuntimeException;

/** Kesalahan bisnis inventory dengan pesan yang bisa langsung ditampilkan ke pengguna. */
class InventoryException extends RuntimeException {}
