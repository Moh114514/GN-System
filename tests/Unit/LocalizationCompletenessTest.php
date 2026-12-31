<?php

namespace Tests\Unit;

use Illuminate\Support\Facades\File;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class LocalizationCompletenessTest extends TestCase
{
    public function test_chinese_and_korean_catalogs_have_identical_files_and_keys(): void
    {
        $chineseFiles = collect(File::files(lang_path('zh_CN')))->map->getFilename()->sort()->values()->all();
        $koreanFiles = collect(File::files(lang_path('ko_KR')))->map->getFilename()->sort()->values()->all();
        $this->assertSame($chineseFiles, $koreanFiles);

        foreach ($chineseFiles as $filename) {
            $chinese = require lang_path('zh_CN/'.$filename);
            $korean = require lang_path('ko_KR/'.$filename);
            $this->assertIsArray($chinese);
            $this->assertIsArray($korean);
            $this->assertSame(
                $this->flattenedKeys($chinese),
                $this->flattenedKeys($korean),
                "Translation key mismatch in {$filename}",
            );
        }
    }

    public function test_chinese_and_korean_json_catalogs_have_identical_keys(): void
    {
        $chinesePath = lang_path('zh_CN.json');
        $koreanPath = lang_path('ko_KR.json');
        $this->assertFileExists($chinesePath);
        $this->assertFileExists($koreanPath);

        $chinese = json_decode(File::get($chinesePath), true, 512, JSON_THROW_ON_ERROR);
        $korean = json_decode(File::get($koreanPath), true, 512, JSON_THROW_ON_ERROR);
        $this->assertIsArray($chinese);
        $this->assertIsArray($korean);

        $chineseKeys = array_keys($chinese);
        $koreanKeys = array_keys($korean);
        sort($chineseKeys);
        sort($koreanKeys);

        $this->assertSame($chineseKeys, $koreanKeys, 'Translation key mismatch between zh_CN.json and ko_KR.json');
    }

    public function test_blade_static_translation_keys_resolve_in_both_locales(): void
    {
        $arrayKeys = [
            'imports.statuses.*',
            'imports.stages.*',
            'search.page.exports.statuses',
            'dashboard.export.metric_labels',
            'dashboard.export.chart_labels',
        ];
        $missing = [];
        $pattern = '/(?<![A-Za-z0-9_])(?:__|@lang)\(\s*([\'"])((?:\\\\.|(?!\1).)+)\1\s*(?:,|\))/';

        foreach (File::allFiles(resource_path('views')) as $file) {
            if (! str_ends_with($file->getFilename(), '.blade.php')) {
                continue;
            }
            $contents = File::get($file->getPathname());
            if (! preg_match_all($pattern, $contents, $matches, PREG_SET_ORDER)) {
                continue;
            }

            foreach ($matches as $match) {
                $key = stripcslashes($match[2]);
                if (str_contains($key, '$') || str_ends_with($key, '.') || $this->isAllowedArrayKey($key, $arrayKeys)) {
                    continue;
                }
                if (str_contains($contents, "'{$key}'.") || str_contains($contents, "\"{$key}\".")) {
                    continue;
                }

                foreach (['zh_CN', 'ko_KR'] as $locale) {
                    $resolved = trans($key, [], $locale);
                    if (! is_string($resolved) || $resolved === $key) {
                        $missing[] = sprintf('%s [%s] %s', $file->getRelativePathname(), $locale, $key);
                    }
                }
            }
        }

        $missing = array_values(array_unique($missing));
        $this->assertSame([], $missing, "Missing static Blade translation keys:\n".implode("\n", $missing));
    }

    public function test_javascript_sources_do_not_contain_fixed_chinese_copy(): void
    {
        foreach (File::allFiles(resource_path('js')) as $file) {
            if ($file->getExtension() !== 'js') {
                continue;
            }
            $contents = File::get($file->getPathname());

            $this->assertDoesNotMatchRegularExpression(
                '/[\x{3400}-\x{4DBF}\x{4E00}-\x{9FFF}]/u',
                $contents,
                'Fixed Chinese copy remains in resources/js/'.$file->getRelativePathname(),
            );
        }
    }

    public function test_catalogs_do_not_leave_identical_untranslated_english_sentences_in_both_locales(): void
    {
        $allowlist = [
            'navigation.json:GN-System CRM',
            'common.app_name',
            'config.user_management.dingtalk_mention_types.user_id',
        ];
        $suspect = [];

        $chineseFiles = collect(File::files(lang_path('zh_CN')))->map->getFilename()->sort()->values()->all();
        foreach ($chineseFiles as $filename) {
            $zh = $this->flattenedValues(require lang_path('zh_CN/'.$filename), pathinfo($filename, PATHINFO_FILENAME));
            $ko = $this->flattenedValues(require lang_path('ko_KR/'.$filename), pathinfo($filename, PATHINFO_FILENAME));
            foreach ($zh as $key => $zhValue) {
                $koValue = $ko[$key] ?? null;
                if (! is_string($koValue) || $zhValue !== $koValue || in_array($key, $allowlist, true)) {
                    continue;
                }
                if ($this->looksLikeUntranslatedEnglishPhrase($zhValue)) {
                    $suspect[] = "{$key}: {$zhValue}";
                }
            }
        }

        $zhJson = json_decode(File::get(lang_path('zh_CN.json')), true, 512, JSON_THROW_ON_ERROR);
        $koJson = json_decode(File::get(lang_path('ko_KR.json')), true, 512, JSON_THROW_ON_ERROR);
        foreach ($zhJson as $key => $zhValue) {
            $koValue = $koJson[$key] ?? null;
            if (! is_string($zhValue) || ! is_string($koValue) || $zhValue !== $koValue) {
                continue;
            }
            if ($this->looksLikeUntranslatedEnglishPhrase($zhValue)) {
                $suspect[] = "json:{$key}: {$zhValue}";
            }
        }

        $this->assertSame([], $suspect, "Identical untranslated English phrases found in both locales:\n".implode("\n", $suspect));
    }

    private function looksLikeUntranslatedEnglishPhrase(string $value): bool
    {
        if (preg_match('/[\x{3400}-\x{4DBF}\x{4E00}-\x{9FFF}\x{AC00}-\x{D7AF}\x{3130}-\x{318F}]/u', $value) === 1) {
            return false;
        }

        return preg_match('/[A-Za-z]{2,}\s+[A-Za-z]{2,}/', $value) === 1;
    }

    /**
     * @param  array<int|string, mixed>  $values
     * @return array<string, string>
     */
    private function flattenedValues(array $values, string $prefix = ''): array
    {
        $result = [];
        foreach ($values as $key => $value) {
            $path = $prefix === '' ? (string) $key : $prefix.'.'.$key;
            if (is_array($value)) {
                $result = [...$result, ...$this->flattenedValues($value, $path)];
            } elseif (is_string($value)) {
                $result[$path] = $value;
            }
        }

        return $result;
    }

    /** @param list<string> $allowlist */
    private function isAllowedArrayKey(string $key, array $allowlist): bool
    {
        foreach ($allowlist as $allowed) {
            if (str_ends_with($allowed, '.*')) {
                if (str_starts_with($key, substr($allowed, 0, -1))) {
                    return true;
                }
            } elseif ($key === $allowed) {
                return true;
            }
        }

        return false;
    }

    #[DataProvider('userFacingSourceDirectories')]
    public function test_user_facing_sources_do_not_contain_fixed_chinese_copy(string $directory): void
    {
        foreach (File::allFiles(base_path($directory)) as $file) {
            if (! in_array($file->getExtension(), ['php'], true)) {
                continue;
            }
            if ($directory === 'app/Modules' && ! str_contains($file->getPathname(), DIRECTORY_SEPARATOR.'Presentation'.DIRECTORY_SEPARATOR)) {
                continue;
            }
            $contents = File::get($file->getPathname());
            $contents = str_replace([
                '光年拾捌 Lightyear 18',
                'value="女"',
                'value="男"',
                'value="其他"',
            ], '', $contents);

            $this->assertDoesNotMatchRegularExpression(
                '/[\x{3400}-\x{4DBF}\x{4E00}-\x{9FFF}]/u',
                $contents,
                'Fixed Chinese copy remains in '.$file->getRelativePathname(),
            );
        }
    }

    public function test_runtime_application_boundaries_do_not_embed_fixed_chinese_copy(): void
    {
        foreach ($this->runtimeUserFacingSources() as $relativePath) {
            $path = base_path($relativePath);
            $this->assertFileExists($path);
            $contents = File::get($path);

            $this->assertDoesNotMatchRegularExpression(
                '/[\x{3400}-\x{4DBF}\x{4E00}-\x{9FFF}]/u',
                $contents,
                'Fixed Chinese copy remains in '.$relativePath,
            );
        }
    }

    /**
     * Explicit runtime boundary allowlist. Business data, import compatibility
     * messages, and audit history are intentionally outside this static scan.
     *
     * @return list<string>
     */
    private function runtimeUserFacingSources(): array
    {
        return [
            'app/Modules/Order/Application/Services/OrderManagementWorkspace.php',
            'app/Modules/Reminder/Application/Services/DatabaseOrderReminderReader.php',
            'app/Modules/Reminder/Application/Services/ReminderContentPresenter.php',
            'app/Modules/Reminder/Application/Services/DatabaseTreatmentReminderGateway.php',
            'app/Modules/Report/Application/Services/DashboardExportGenerator.php',
            'app/Modules/Report/Application/Services/ReportSearchExportGenerator.php',
            'app/Modules/Report/Application/Services/DashboardSnapshotPresenter.php',
            'app/Modules/Report/Application/Services/ReportExportFailurePresenter.php',
            'app/Modules/Settlement/Application/Services/SettlementDocumentGenerator.php',
            'app/Modules/Settlement/Application/Services/SettlementRunFailureReportGenerator.php',
            'app/Modules/Reminder/Infrastructure/Notifications/DingTalkClient.php',
            'app/Modules/Auth/Http/Middleware/EnsureUserIsActive.php',
            'app/Modules/Auth/Http/Middleware/RequireTwoFactorForSuperAdmin.php',
        ];
    }

    /** @return array<string, array{string}> */
    public static function userFacingSourceDirectories(): array
    {
        return [
            'module presentation classes' => ['app/Modules'],
            'Blade views' => ['resources/views'],
        ];
    }

    /**
     * @param  array<int|string, mixed>  $values
     * @return array<int, string>
     */
    private function flattenedKeys(array $values, string $prefix = ''): array
    {
        $keys = [];
        foreach ($values as $key => $value) {
            $path = $prefix === '' ? (string) $key : $prefix.'.'.$key;
            if (is_array($value)) {
                $keys = [...$keys, ...$this->flattenedKeys($value, $path)];
            } else {
                $keys[] = $path;
            }
        }
        sort($keys);

        return $keys;
    }
}
