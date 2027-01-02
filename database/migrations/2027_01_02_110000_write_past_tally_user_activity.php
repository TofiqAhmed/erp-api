<?php

use App\Modules\TallySync\Models\TallySyncEvent;
use App\Modules\TallySync\Services\TallyAgentLineUsers;
use Illuminate\Database\Migrations\Migration;

/**
 * Names the users behind the lines already on the Activity list.
 */
return new class extends Migration
{
    public function up(): void
    {
        app(TallyAgentLineUsers::class)->writePast();
    }

    public function down(): void
    {
        TallySyncEvent::query()->whereNotNull('tally_user')->delete();
    }
};
