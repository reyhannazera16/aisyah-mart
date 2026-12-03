<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class JournalEntryLine extends Model
{
    public $timestamps = false;

    protected $guarded = ['id'];

    protected $casts = ['date' => 'date', 'debit' => 'decimal:2', 'credit' => 'decimal:2'];

    public function account()
    {
        return $this->belongsTo(Account::class);
    }

    public function entry()
    {
        return $this->belongsTo(JournalEntry::class, 'journal_entry_id');
    }
}
