<?php

namespace App\Models;

use App\Http\Utilities;
use Illuminate\Database\Eloquent\Model;

class Diary extends Model
{
    protected $table = 'diary';
    /**
     * The attributes that are mass assignable.
     *
     * @var array
     */
    protected $fillable = [
        'call_sign', 'diary_url', 'qth_name', 'qth_locator', 'qth_locator_lon', 'qth_locator_lat',
        'qso_count', 'created_at', 'updated_at', 'score_points', 'email', 'category_id', 'contest_id', 'user_id'
    ];

    /**
     * The attributes excluded from the model's JSON form.
     *
     * @var array
     */
    protected $hidden = [ 'email', 'category_id', 'contest_id' ];

    protected $casts = [];

    public static function submit(array $data, int $contestId, int $categoryId, ?int $userId = null): self
    {
        $locator = strtoupper($data['qthLocator']);
        [$lon, $lat] = Utilities::locatorToGps($locator);

        return self::create([
            'contest_id' => $contestId,
            'category_id' => $categoryId,
            'user_id' => $userId,
            'diary_url' => ($data['diaryUrl'] ?? '') !== '' ? $data['diaryUrl'] : null,
            'call_sign' => $data['callSign'],
            'qth_name' => $data['qthName'],
            'qth_locator' => $locator,
            'qth_locator_lon' => $lon,
            'qth_locator_lat' => $lat,
            'qso_count' => $data['qsoCount'],
            'email' => $data['email'],
        ]);
    }

    // Keep imported values intact. Some older records contain notes or a bare www host.
    public function getDiaryLinkAttribute(): ?string
    {
        $url = trim((string) $this->diary_url);
        if (str_starts_with(strtolower($url), 'www.')) {
            $url = 'https://'.$url;
        }
        if (! preg_match('~^https?://~i', $url) || strpbrk($url, "<>\"'\\") !== false) {
            return null;
        }

        return filter_var($url, FILTER_VALIDATE_URL) !== false ? $url : null;
    }

    public function category()
    {
        return $this->belongsTo(Category::class);
    }

    public function contest()
    {
        return $this->belongsTo(Contest::class);
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function scopeOfCategory($query, $id)
    {
        return $query->whereCategory_id($id);
    }

    public function scopeOfContest($query, $id)
    {
        return $query->whereContest_id($id);
    }

    public function scopeSortByDesc($query, $SortByDesc)
    {
        return $query->orderBy($SortByDesc, 'desc');
    }
}
