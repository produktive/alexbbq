<?php

namespace App\Services;

use App\Models\Cook;
use App\Models\Smoker;
use App\Support\RichEditorDocument;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;

class CookTransfer
{
    public function export(int $id): array
    {
        $cook = DB::table('cooks')->join('smokers', 'smokers.id', '=', 'cooks.smoker_id')
            ->where('cooks.id', $id)->whereNotNull('ended_at')
            ->first(['title', 'description', 'cooks.created_at', 'ended_at', 'smokers.name as smoker']);
        abort_unless($cook, 404);

        $images = new TransferImages;
        $files = [];
        foreach ($images->paths($cook->description) as $path) {
            $files[$path] = base64_encode($images->read($path));
        }

        return [
            'format' => 'alexbbq.cook.v2',
            'images' => $files,
            'cook' => $cook,
            'readings' => DB::table('readings')->where('cook_id', $id)->orderBy('id')
                ->get(['time', 'probe_food', 'probe_bbq', 'note']),
        ];
    }

    public function import(string $json, int $owner): int
    {
        $data = json_decode($json, true, 16, JSON_THROW_ON_ERROR);
        $date = 'date_format:Y-m-d H:i:s';
        Validator::make((array) $data, [
            'format' => 'required|in:alexbbq.cook.v1,alexbbq.cook.v2',
            'images' => 'sometimes|array',
            'cook' => 'required|array:title,description,smoker,created_at,ended_at',
            'cook.title' => 'required|string|max:255',
            'cook.description' => 'nullable|string',
            'cook.smoker' => 'required|string|max:255',
            'cook.created_at' => "present|nullable|$date",
            'cook.ended_at' => "required|$date|after_or_equal:cook.created_at",
            'readings' => 'present|array|list',
        ])->validate();

        $images = new TransferImages;
        try {
            return DB::transaction(function () use ($data, $date, $owner, $images) {
                $cook = $data['cook'];
                $description = $images->restore(RichEditorDocument::sanitizeHtml($cook['description'] ?? null), function (string $path) use ($data) {
                    if ($data['format'] === 'alexbbq.cook.v1') {
                        return Storage::disk('public')->get($path);
                    }
                    $encoded = $data['images'][$path] ?? null;

                    return is_string($encoded) ? base64_decode($encoded, true) ?: null : null;
                });
                $smoker = Smoker::firstOrCreate(['name' => $cook['smoker']]);
                $id = DB::table('cooks')->insertGetId([
                    'smoker_id' => $smoker->id, 'user_id' => $owner,
                    'title' => $cook['title'], 'description' => $description,
                    'created_at' => $cook['created_at'], 'ended_at' => $cook['ended_at'], 'updated_at' => now(),
                ]);

                foreach (array_chunk($data['readings'], 100) as $batch) {
                    $rows = [];
                    foreach ($batch as $reading) {
                        $rows[] = ['cook_id' => $id] + Validator::make((array) $reading, [
                            'time' => "required|$date",
                            'probe_food' => 'present|nullable|integer',
                            'probe_bbq' => 'present|nullable|integer',
                            'note' => 'present|nullable|string',
                        ])->validate();
                    }
                    DB::table('readings')->insert($rows);
                }
                Cook::flushRequestCache();

                return $id;
            });
        } catch (\Throwable $error) {
            $images->rollback();
            throw $error;
        }
    }
}
