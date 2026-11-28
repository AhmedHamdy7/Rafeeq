<?php

namespace App\Domains\SupportChat\Models;

use Database\Factories\SupportCannedReplyFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/** A saved answer staff insert into a reply with one click. */
#[Fillable(['title', 'body', 'created_by'])]
class SupportCannedReply extends Model
{
    /** @use HasFactory<SupportCannedReplyFactory> */
    use HasFactory, HasUlids;
}
