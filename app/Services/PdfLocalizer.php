<?php

namespace App\Services;

use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;

/**
 * Renders any Blade PDF view in English (en), Sinhala (si), or Tamil (ta)
 * with embedded Noto Sans Sinhala / Noto Sans Tamil TrueType fonts and
 * everyday, user-friendly Sri Lankan wording (zero technical jargon).
 */
class PdfLocalizer
{
    public static function resolveLang(?Request $request): string
    {
        if (! $request) {
            return 'en';
        }
        $raw = strtolower(trim((string) ($request->query('lang') ?: $request->header('Accept-Language', 'en'))));
        if (str_starts_with($raw, 'si')) {
            return 'si';
        }
        if (str_starts_with($raw, 'ta')) {
            return 'ta';
        }
        return 'en';
    }

    public static function loadView(?Request $request, string $view, array $data = [])
    {
        $lang = self::resolveLang($request);
        $html = view($view, $data)->render();

        if ($lang !== 'en') {
            $html = self::translateHtml($html, $lang);

            // Use mPDF with OpenType Layout (useOTL => 0xFF) for Sinhala & Tamil
            // so kombuwa, vowel signs, halants, and ligatures shape 100% legibly.
            $mpdfBytes = self::renderWithMpdf($html, $lang);
            if ($mpdfBytes !== null) {
                return new class($mpdfBytes) {
                    public function __construct(private string $bytes) {}
                    public function output(): string { return $this->bytes; }
                    public function download(string $filename = 'report.pdf')
                    {
                        return response($this->bytes, 200, [
                            'Content-Type' => 'application/pdf',
                            'Content-Disposition' => 'attachment; filename="' . $filename . '"',
                            'Content-Length' => (string) strlen($this->bytes),
                        ]);
                    }
                };
            }

            $html = self::injectFontCss($html, $lang);
            $fontCacheDir = storage_path('fonts');
            if (! is_dir($fontCacheDir)) {
                @mkdir($fontCacheDir, 0775, true);
            }
        }

        return Pdf::loadHTML($html, 'UTF-8')
            ->setOption('isHtml5ParserEnabled', true)
            ->setOption('isRemoteEnabled', false)
            ->setOption('chroot', base_path());
    }

    private static function renderWithMpdf(string $html, string $lang): ?string
    {
        if (! class_exists(\Mpdf\Mpdf::class)) {
            return null;
        }

        try {
            $tmpDir = is_writable(storage_path('app'))
                ? storage_path('app/mpdf_tmp')
                : '/tmp/mpdf_tmp';
            if (! is_dir($tmpDir)) {
                @mkdir($tmpDir, 0775, true);
            }

            $defaultConfig = (new \Mpdf\Config\ConfigVariables())->getDefaults();
            $fontDirs = $defaultConfig['fontDir'];

            $defaultFontConfig = (new \Mpdf\Config\FontVariables())->getDefaults();
            $fontData = $defaultFontConfig['fontdata'];

            $isSi = $lang === 'si';
            $fontKey = $isSi ? 'dejavusans' : 'freeserif';

            $mpdf = new \Mpdf\Mpdf([
                'mode' => 'utf-8',
                'format' => 'A4',
                'tempDir' => $tmpDir,
                'fontDir' => array_merge($fontDirs, [resource_path('fonts'), base_path('libs/mpdf/ttfonts')]),
                'fontdata' => array_merge($fontData, [
                    'dejavusans' => [
                        'R' => 'DejaVuSans.ttf',
                        'B' => 'DejaVuSans-Bold.ttf',
                        'I' => 'DejaVuSans-Oblique.ttf',
                        'BI' => 'DejaVuSans-BoldOblique.ttf',
                    ],
                    'kaputaunicode' => [
                        'R' => 'kaputaunicode.ttf',
                        'B' => 'kaputaunicode.ttf',
                        'I' => 'kaputaunicode.ttf',
                        'BI' => 'kaputaunicode.ttf',
                        'useOTL' => 0xFF,
                    ],
                    'freeserif' => [
                        'R' => 'FreeSerif.ttf',
                        'B' => 'FreeSerif.ttf',
                        'I' => 'FreeSerif.ttf',
                        'BI' => 'FreeSerif.ttf',
                        'useOTL' => 0xFF,
                    ],
                ]),
                'default_font' => $fontKey,
                'autoScriptToLang' => false,
                'autoLangToFont' => false,
            ]);

            // Replace non-breaking space entity which can show as a missing box in some fonts
            $html = str_replace(['&nbsp;', "\u{00A0}"], ' ', $html);

            if ($isSi) {
                $html = self::wrapSinhalaRuns($html);
                $overrideCss = "<style>body, table, th, td, div, p, span, h1, h2, h3, h4, li, strong { font-family: 'dejavusans', sans-serif !important; } .si-f { font-family: 'kaputaunicode' !important; font-weight: normal !important; }</style>";
            } else {
                $overrideCss = "<style>body, table, th, td, div, p, span, h1, h2, h3, h4, li, strong { font-family: 'freeserif', 'dejavusans', sans-serif !important; }</style>";
            }

            if (stripos($html, '</head>') !== false) {
                $html = preg_replace('/<\/head>/i', $overrideCss . "\n</head>", $html, 1) ?? $html;
            } else {
                $html = $overrideCss . $html;
            }

            $mpdf->WriteHTML($html);
            $bytes = $mpdf->Output('', \Mpdf\Output\Destination::STRING_RETURN);
            if (is_string($bytes) && str_starts_with($bytes, '%PDF-')) {
                return $bytes;
            }
        } catch (\Throwable $e) {
            \Log::warning('mPDF render failed, falling back to DomPDF: ' . $e->getMessage());
        }

        return null;
    }

    /**
     * Wrap contiguous Sinhala Unicode runs inside HTML text nodes in <span class="si-f">
     * so Sinhala renders with kaputaunicode (OpenType OTL) while Latin text, numbers, and
     * symbols render with DejaVuSans — preventing missing-glyph boxes on English names/Rs.
     */
    private static function wrapSinhalaRuns(string $html): string
    {
        $parts = preg_split('/(<style\b[^>]*>.*?<\/style>|<script\b[^>]*>.*?<\/script>|<[^>]+>)/is', $html, -1, PREG_SPLIT_DELIM_CAPTURE);
        if (! is_array($parts)) {
            return $html;
        }
        foreach ($parts as $i => $segment) {
            if ($i % 2 === 1 || $segment === '') {
                continue;
            }
            $parts[$i] = preg_replace('/[\x{0D80}-\x{0DFF}\x{200C}\x{200D}]+/u', '<span class="si-f">$0</span>', $segment) ?? $segment;
        }
        return implode('', $parts);
    }

    private static function injectFontCss(string $html, string $lang): string
    {
        $isSi = $lang === 'si';
        $family = $isSi ? 'NotoSansSinhala' : 'NotoSansTamil';
        $regPath = 'file://' . str_replace('\\', '/', resource_path($isSi ? 'fonts/NotoSansSinhala-Regular.ttf' : 'fonts/NotoSansTamil-Regular.ttf'));
        $boldPath = 'file://' . str_replace('\\', '/', resource_path($isSi ? 'fonts/NotoSansSinhala-Bold.ttf' : 'fonts/NotoSansTamil-Bold.ttf'));

        $css = <<<CSS
<meta http-equiv="Content-Type" content="text/html; charset=utf-8"/>
<style>
@font-face {
    font-family: '{$family}';
    font-style: normal;
    font-weight: 400;
    src: url('{$regPath}') format('truetype');
}
@font-face {
    font-family: '{$family}';
    font-style: normal;
    font-weight: 700;
    src: url('{$boldPath}') format('truetype');
}
body, table, th, td, div, p, span, h1, h2, h3, h4, li, strong {
    font-family: '{$family}', 'DejaVu Sans', sans-serif !important;
}
</style>
CSS;

        if (stripos($html, '</head>') !== false) {
            return preg_replace('/<\/head>/i', $css . "\n</head>", $html, 1) ?? $html;
        }
        return $css . $html;
    }

    private static function translateHtml(string $html, string $lang): string
    {
        // Split HTML into tags / style blocks vs visible text nodes so CSS & attributes are never touched
        $parts = preg_split('/(<style\b[^>]*>.*?<\/style>|<script\b[^>]*>.*?<\/script>|<[^>]+>)/is', $html, -1, PREG_SPLIT_DELIM_CAPTURE);
        if (! is_array($parts)) {
            return $html;
        }

        $phrases = $lang === 'si' ? self::siPhrases() : self::taPhrases();
        $patterns = $lang === 'si' ? self::siPatterns() : self::taPatterns();

        foreach ($parts as $i => $segment) {
            // Odd indices are tags/style blocks
            if ($i % 2 === 1 || trim($segment) === '') {
                continue;
            }
            $decoded = html_entity_decode($segment, ENT_QUOTES | ENT_HTML5, 'UTF-8');
            $translated = self::translateText($decoded, $phrases, $patterns);
            $parts[$i] = htmlspecialchars($translated, ENT_NOQUOTES | ENT_SUBSTITUTE, 'UTF-8');
        }

        return implode('', $parts);
    }

    private static function translateText(string $text, array $phrases, array $patterns): string
    {
        $trimmed = trim($text);
        if ($trimmed === '' || ! preg_match('/[A-Za-z]/', $trimmed)) {
            return $text;
        }

        // Preserve leading/trailing whitespace
        preg_match('/^(\s*)(.*?)(\s*)$/s', $text, $ws);
        $lead = $ws[1] ?? '';
        $core = $ws[2] ?? $trimmed;
        $trail = $ws[3] ?? '';

        // 1. Direct exact match
        if (isset($phrases[$core])) {
            return $lead . $phrases[$core] . $trail;
        }

        // 2. Apply regex & substring phrase replacements
        $out = $core;
        foreach ($patterns as [$regex, $replacement]) {
            if (is_callable($replacement)) {
                $out = preg_replace_callback($regex, $replacement, $out) ?? $out;
            } else {
                $out = preg_replace($regex, $replacement, $out) ?? $out;
            }
        }

        // 3. Longer dictionary phrases inside longer sentences
        foreach ($phrases as $en => $loc) {
            if (strlen($en) >= 4 && str_contains($out, $en)) {
                $out = str_replace($en, $loc, $out);
            }
        }

        return $lead . $out . $trail;
    }

    private static function siPhrases(): array
    {
        return [
            // Report Titles
            'SeettuSure Financial Report' => 'SeettuSure මුදල් වාර්තාව',
            'SeettuSure Individual Payout Statement' => 'SeettuSure පුද්ගලික අවසාන මුදල් ප්‍රකාශය',
            'Individual Payout Statement' => 'පුද්ගලික අවසාන මුදල් ප්‍රකාශය',
            'Early-Exit Settlement Statement' => 'මැදදී ඉවත්වීමේ මුදල් පියවීම් ප්‍රකාශය',
            'SeettuSure Early-Exit Settlement Statement' => 'SeettuSure මැදදී ඉවත්වීමේ මුදල් ප්‍රකාශය',
            'Individual Member Contribution Report' => 'තනි සාමාජිකයෙකුගේ ගෙවීම් වාර්තාව',
            'Group Financial Summary Report' => 'සීට්ටුවේ සම්පූර්ණ මුදල් වාර්තාව',
            'Outstanding Payments Report' => 'ගෙවීමට ඉතිරි හිඟ මුදල් වාර්තාව',
            'Late-Payment Report' => 'ප්‍රමාද වූ ගෙවීම් වාර්තාව',
            'Penalty Report' => 'දඩ මුදල් වාර්තාව',
            'Payout Report' => 'අවසාන මුදල් ලැබීම් වාර්තාව',
            'Settlement Report' => 'මුදල් පියවීම් වාර්තාව',
            'Agreement Completion Report' => 'සීට්ටු නීති සහ අවසන් කිරීමේ වාර්තාව',
            'Policy Comparison Report' => 'නීති සංසන්දන වාර්තාව',
            'Settlement Policy Comparison Summary' => 'සීට්ටු නීති සංසන්දන වාර්තාව',
            'Financial Risk Simulation Report' => 'අවදානම් පෙරහුරු වාර්තාව',
            'Financial Risk Simulation Summary' => 'අවදානම් පෙරහුරු වාර්තාව',
            'Daily Financial Report' => 'දිනපතා මුදල් වාර්තාව',
            'Weekly Financial Report' => 'සතිපතා මුදල් වාර්තාව',
            'Monthly Financial Report' => 'මාසික මුදල් වාර්තාව',
            'Custom Date-Range Financial Report' => 'තෝරාගත් දින මුදල් වාර්තාව',
            'Daily Report' => 'දිනපතා වාර්තාව',
            'Weekly Report' => 'සතිපතා වාර්තාව',
            'Monthly Report' => 'මාසික වාර්තාව',

            // Common Headers & Labels
            'Group:' => 'සීට්ටු කණ්ඩායම:',
            'Invite Code:' => 'ආරාධනා කේතය:',
            'Generated On:' => 'සැකසූ දිනය:',
            'Generated:' => 'සැකසූ දිනය:',
            'Statement #:' => 'ප්‍රකාශ අංකය:',
            'Group Summary' => 'සීට්ටුවේ සාරාංශය',
            'Monthly Payment:' => 'මාසික වාරිකය:',
            'Weekly Payment:' => 'සතිපතා වාරිකය:',
            'Daily Payment:' => 'දිනපතා වාරිකය:',
            'Duration:' => 'සම්පූර්ණ කාලය:',
            'Status:' => 'තත්ත්වය:',
            'Total Collected So Far:' => 'දැනට එකතු වූ මුළු මුදල:',
            'Penalty Rule:' => 'දඩ නීතිය:',
            'Expected Final Payouts (if every member finishes all payments)' => 'අපේක්ෂිත අවසාන මුදල් ලැබීම් (සියලු ගෙවීම් අවසන් කළ විට)',
            'Final End-of-Agreement Payouts' => 'සීට්ටුව අවසානයේ ලැබෙන මුදල්',
            'Verified Payment Records' => 'තහවුරු කළ ගෙවීම් වාර්තා',
            'Payout Calculation Breakdown' => 'අවසාන මුදල ගණනය කළ හැටි',
            'Settlement Calculation Breakdown' => 'මුදල් පියවීම ගණනය කළ හැටි',
            'End-of-Agreement Payout Rule:' => 'අවසාන මුදල් ලැබීමේ නීතිය:',
            'No Early Payout Rule:' => 'මැදදී මුදල් ලබා නොදීමේ නීතිය:',
            'Payment Protection:' => 'ගෙවීම් ආරක්ෂාව:',
            'SeettuSure Verified Report:' => 'SeettuSure තහවුරු කළ වාර්තාව:',
            'All figures in this report are generated directly from the group\'s agreed rules and verified payment records.' =>
                'මෙම වාර්තාවේ සියලුම ගණන් ඔබේ සීට්ටුවේ එකඟ වූ නීති සහ සටහන් වූ ගෙවීම් අනුව සකසා ඇත.',
            'No early payouts are issued; all payouts are released at the end of the agreement.' =>
                'මැදදී මුදල් ලබා නොදේ; සියලුම සාමාජිකයන්ට සීට්ටුව අවසානයේ මුදල් හිමිවේ.',
            'No early payouts are issued. Every member receives their final payout at the end of the agreement term' =>
                'මැදදී මුදල් ලබා නොදේ. සියලුම සාමාජිකයන්ට සීට්ටුව අවසානයේ තම මුදල හිමිවේ',
            'Every payment receipt above is digitally signed on the member\'s phone and protected against unauthorised edits or deletion' =>
                'ඉහත සෑම ගෙවීම් රිසිට්පතක්ම සාමාජිකයාගේ දුරකථනයෙන් තහවුරු කර වෙනස් කළ නොහැකි ලෙස ආරක්ෂා කර ඇත',

            // Table Columns & Fields
            'Member' => 'සාමාජිකයා',
            'Member:' => 'සාමාජිකයා:',
            'Organiser' => 'සංවිධායක',
            'Participation Status:' => 'සාමාජික තත්ත්වය:',
            'Group Rules:' => 'සීට්ටු නීති:',
            'Group Term:' => 'සීට්ටු කාලය:',
            'Statement Type:' => 'ප්‍රකාශ වර්ගය:',
            'Final End-of-Agreement Payout Statement' => 'අවසාන මුදල් ප්‍රකාශය',
            'Expected Payout Statement' => 'අපේක්ෂිත මුදල් ප්‍රකාශය',
            'Request Status:' => 'ඉල්ලීමේ තත්ත්වය:',
            'Submitted On:' => 'යොමු කළ දිනය:',
            'Member\'s Reason:' => 'සාමාජිකයාගේ හේතුව:',
            'Reviewed By:' => 'පරීක්ෂා කළේ:',
            'Organiser Note:' => 'සංවිධායක සටහන:',
            'Agreement Rule Applied:' => 'අදාළ සීට්ටු නීතිය:',
            'Explanation:' => 'පැහැදිලි කිරීම:',
            'Item' => 'විස්තරය',
            'Amount' => 'මුදල',
            'Paid' => 'ගෙවූ මුදල',
            'Remaining Unpaid' => 'ගෙවීමට ඉතිරි',
            'Remaining Balance' => 'ඉතිරි මුදල',
            'Balance Left' => 'ඉතිරි මුදල',
            'Outstanding Balance' => 'ගෙවීමට ඉතිරි මුදල',
            'Expected Total' => 'මුළු එකතුවිය යුතු',
            'Collected So Far' => 'දැනට එකතු වූ',
            'Collected' => 'එකතු වූ',
            'Late Fees' => 'ප්‍රමාද ගාස්තු',
            'Late Fee' => 'ප්‍රමාද ගාස්තුව',
            'Penalty' => 'දඩ මුදල',
            'Penalties' => 'දඩ මුදල්',
            'Final Payout' => 'අවසාන ලැබීම',
            'Expected Payout' => 'අපේක්ෂිත ලැබීම',
            'Receipt #' => 'රිසිට් #',
            'Date' => 'දිනය',
            'Due Date' => 'ගෙවිය යුතු දිනය',
            'Paid Date' => 'ගෙවූ දිනය',
            'Status' => 'තත්ත්වය',
            'Period' => 'වාරිකය',
            'Rule' => 'නීතිය',
            'Reason' => 'හේතුව',
            'Type' => 'වර්ගය',
            'Role' => 'කාර්යය',
            'Progress' => 'ප්‍රගතිය',
            'Overdue' => 'ප්‍රමාදයි',
            'Due Now' => 'දැන් ගෙවිය යුතු',
            'Upcoming' => 'ඉදිරියට ඇති',
            'Paid on Time (Verified)' => 'වෙලාවට ගෙවා ඇත (තහවුරුයි)',
            'Paid Late (Verified)' => 'ප්‍රමාදවී ගෙවා ඇත (තහවුරුයි)',
            'Paid on Time' => 'වෙලාවට ගෙවා ඇත',
            'Paid Late' => 'ප්‍රමාදවී ගෙවා ඇත',
            'No payments recorded yet.' => 'තවම කිසිම ගෙවීමක් සටහන් කර නැත.',
            'No contributions recorded yet.' => 'තවම කිසිම ගෙවීමක් සටහන් කර නැත.',
            'No records to display.' => 'පෙන්වීමට වාර්තා කිසිවක් නැත.',
            'Active' => 'ක්‍රියාත්මකයි',
            'Completed' => 'අවසන්',
            'Ended' => 'අවසන්',
            'Exited' => 'ඉවත් විය',
            'Paused' => 'නතර කර ඇත',
            'Defaulted' => 'පැහැර හැර ඇත',
            'Approved' => 'අනුමතයි',
            'Declined' => 'ප්‍රතික්ෂේපයි',
            'Cancelled' => 'අවලංගුයි',
            'Waiting for Review' => 'පරීක්ෂා කරන තෙක්',
            'Unpaid' => 'නොගෙවූ',
            'Waived' => 'නිදහස් කළ',
            'Cleared' => 'ගෙවා අවසන්',
            'Paid / Cleared' => 'ගෙවා අවසන්',
            'This Month vs. Last Month' => 'මේ මාසය සහ ගිය මාසය',
            'Expected vs. Collected' => 'එකතු විය යුතු සහ එකතු වූ මුදල',
            'Missed & Overdue Payments' => 'මගහැරුණු සහ ප්‍රමාද ගෙවීම්',
            'Member-Wise Payment History' => 'සාමාජිකයන්ගේ ගෙවීම් විස්තරය',
            'Payout & Settlement Summary' => 'අවසාන මුදල් ලැබීම් සාරාංශය',
            'Collection Rate' => 'එකතු වීමේ ප්‍රතිශතය',
            'On-Time Rate' => 'වෙලාවට ගෙවූ ප්‍රතිශතය',
            'Completed Contributions' => 'ගෙවා අවසන් කළ වාරික',
            'Total Paid Contributions' => 'දැනට ගෙවූ මුළු මුදල',
            'Final Payout at Term End' => 'අවසානයේ අතට ලැබෙන මුදල',
            'Early-Exit Penalty' => 'කලින් ඉවත්වීමේ දඩය',
            'Kept in Group Pool' => 'සීට්ටුවේ රඳවාගත් මුදල',
            'Final Settlement Amount' => 'අවසානයේ ලැබෙන මුදල',
            'Low Risk' => 'අඩු අවදානම',
            'Medium Risk' => 'මධ්‍යම අවදානම',
            'High Risk' => 'වැඩි අවදානම',
            'Advantages' => 'වාසි',
            'Disadvantages' => 'අවාසි',
            'Fairness' => 'සාධාරණ බව',
            'Group Shortfall' => 'සීට්ටුවේ හිඟය',
            'Percentage of unpaid amount' => 'නොගෙවූ මුදලින් ප්‍රතිශතයක්',
            'Percentage of total Seettu' => 'මුළු සීට්ටු මුදලින් ප්‍රතිශතයක්',
            'Flat: one period contribution' => 'එක් වාරිකයක මුදලක්',
            'Early exit:' => 'මැදදී ඉවත්වීම:',
            'Month' => 'මාසය',
            'Week' => 'සතිය',
            'Day' => 'දිනය',
        ];
    }

    private static function siPatterns(): array
    {
        return [
            ['/Group Members \((\d+)\)/', fn ($m) => "සීට්ටුවේ සාමාජිකයන් ({$m[1]})"],
            ['/Completed Contributions \((\d+) of (\d+)\)/', fn ($m) => "ගෙවා අවසන් කළ වාරික ({$m[1]} / {$m[2]})"],
            ['/Group Rules \(Version (\d+)\):/', fn ($m) => "සීට්ටු නීති (අදියර {$m[1]}):"],
            ['/Late fee ([0-9.]+)% after (\d+) grace day\(s\)/', fn ($m) => "සහන දින {$m[2]} කට පසු {$m[1]}% ප්‍රමාද ගාස්තුව"],
            ['/\((\d+) protected record\(s\) on file\)/', fn ($m) => "(ආරක්ෂිත වාර්තා {$m[1]} ක් සුරැකී ඇත)"],
            ['/(\d{4}-\d{2}-\d{2}) to (\d{4}-\d{2}-\d{2})/', fn ($m) => "{$m[1]} සිට {$m[2]} දක්වා"],
            ['/Generated on ([0-9:\-\s]+)/', fn ($m) => "සැකසූ දිනය: {$m[1]}"],
            ['/\bMonth (\d+) of (\d+)\b/', fn ($m) => "මාසය {$m[1]} / {$m[2]}"],
            ['/\bWeek (\d+) of (\d+)\b/', fn ($m) => "සතිය {$m[1]} / {$m[2]}"],
            ['/\bDay (\d+) of (\d+)\b/', fn ($m) => "දිනය {$m[1]} / {$m[2]}"],
            ['/\bMonth (\d+)\b/', fn ($m) => "මාසය {$m[1]}"],
            ['/\bWeek (\d+)\b/', fn ($m) => "සතිය {$m[1]}"],
            ['/\bDay (\d+)\b/', fn ($m) => "දිනය {$m[1]}"],
            ['/\b(\d+) months\b/', fn ($m) => "මාස {$m[1]}"],
            ['/\b(\d+) weeks\b/', fn ($m) => "සති {$m[1]}"],
            ['/\b(\d+) days\b/', fn ($m) => "දින {$m[1]}"],
            ['/\bMonth #/', fn () => 'මාසය #'],
            ['/\bWeek #/', fn () => 'සතිය #'],
            ['/\bDay #/', fn () => 'දිනය #'],
            ['/Paid money refunded minus penalty at term end/', fn () => 'දඩය අඩු කර ඉතිරිය අවසානයේ ආපසු ලැබේ'],
            ['/Paid money kept by group/', fn () => 'ගෙවූ මුදල් සීට්ටුවට හිමිවේ'],
        ];
    }

    private static function taPhrases(): array
    {
        return [
            // Report Titles
            'SeettuSure Financial Report' => 'SeettuSure நிதி அறிக்கை',
            'SeettuSure Individual Payout Statement' => 'SeettuSure தனிப்பட்ட இறுதிப் பட்டுவாடா பட்டியல்',
            'Individual Payout Statement' => 'தனிப்பட்ட இறுதிப் பட்டுவாடா பட்டியல்',
            'Early-Exit Settlement Statement' => 'இடையில் வெளியேறும் பணத் தீர்வுப் பட்டியல்',
            'SeettuSure Early-Exit Settlement Statement' => 'SeettuSure இடையில் வெளியேறும் பணத் தீர்வுப் பட்டியல்',
            'Individual Member Contribution Report' => 'தனி உறுப்பினர் பண அறிக்கை',
            'Group Financial Summary Report' => 'குழுவின் முழு நிதி அறிக்கை',
            'Outstanding Payments Report' => 'கட்ட வேண்டிய நிலுவை அறிக்கை',
            'Late-Payment Report' => 'தாமதக் கட்டண அறிக்கை',
            'Penalty Report' => 'அபராத அறிக்கை',
            'Payout Report' => 'இறுதிப் பட்டுவாடா அறிக்கை',
            'Settlement Report' => 'பணத் தீர்வு அறிக்கை',
            'Agreement Completion Report' => 'சீட்டு நிறைவு மற்றும் விதிகள் அறிக்கை',
            'Policy Comparison Report' => 'விதிகள் ஒப்பீட்டு அறிக்கை',
            'Settlement Policy Comparison Summary' => 'சீட்டு விதிகள் ஒப்பீட்டு அறிக்கை',
            'Financial Risk Simulation Report' => 'முன்னோட்ட இழப்பு அறிக்கை',
            'Financial Risk Simulation Summary' => 'முன்னோட்ட இழப்பு அறிக்கை',
            'Daily Financial Report' => 'தினசரி நிதி அறிக்கை',
            'Weekly Financial Report' => 'வார நிதி அறிக்கை',
            'Monthly Financial Report' => 'மாத நிதி அறிக்கை',
            'Custom Date-Range Financial Report' => 'தேர்ந்தெடுத்த தேதிகள் நிதி அறிக்கை',
            'Daily Report' => 'தினசரி அறிக்கை',
            'Weekly Report' => 'வார அறிக்கை',
            'Monthly Report' => 'மாத அறிக்கை',

            // Common Headers & Labels
            'Group:' => 'சீட்டு குழு:',
            'Invite Code:' => 'அழைப்பு எண்:',
            'Generated On:' => 'தயாரிக்கப்பட்ட தேதி:',
            'Generated:' => 'தயாரிக்கப்பட்ட தேதி:',
            'Statement #:' => 'பட்டியல் எண்:',
            'Group Summary' => 'குழுவின் சுருக்கம்',
            'Monthly Payment:' => 'மாதத் தவணை:',
            'Weekly Payment:' => 'வாரத் தவணை:',
            'Daily Payment:' => 'தினசரித் தவணை:',
            'Duration:' => 'மொத்த காலம்:',
            'Status:' => 'நிலை:',
            'Total Collected So Far:' => 'இதுவரை சேர்ந்த மொத்தப் பணம்:',
            'Penalty Rule:' => 'அபராத விதி:',
            'Expected Final Payouts (if every member finishes all payments)' => 'எதிர்பார்க்கப்படும் இறுதிப் பட்டுவாடா (அனைவரும் முழுமையாகக் கட்டினால்)',
            'Final End-of-Agreement Payouts' => 'சீட்டு முடிவில் வழங்கும் இறுதிப் பட்டுவாடா',
            'Verified Payment Records' => 'சரிபார்த்த பணப் பதிவுகள்',
            'Payout Calculation Breakdown' => 'இறுதிப் பணக் கணக்கு விவரம்',
            'Settlement Calculation Breakdown' => 'பணத் தீர்வுக் கணக்கு விவரம்',
            'End-of-Agreement Payout Rule:' => 'இறுதிப் பட்டுவாடா விதி:',
            'No Early Payout Rule:' => 'இடையில் பணம் வழங்காத விதி:',
            'Payment Protection:' => 'பணப் பாதுகாப்பு:',
            'SeettuSure Verified Report:' => 'SeettuSure சரிபார்த்த அறிக்கை:',
            'All figures in this report are generated directly from the group\'s agreed rules and verified payment records.' =>
                'இந்த அறிக்கையின் அனைத்துக் கணக்குகளும் குழுவின் விதிகள் மற்றும் சரிபார்த்த பணப் பதிவுகளின்படி தயாரிக்கப்பட்டவை.',
            'No early payouts are issued; all payouts are released at the end of the agreement.' =>
                'இடையில் பணம் வழங்கப்படாது; அனைத்து உறுப்பினர்களுக்கும் சீட்டு முடிவிலேயே பணம் வழங்கப்படும்.',
            'No early payouts are issued. Every member receives their final payout at the end of the agreement term' =>
                'இடையில் பணம் வழங்கப்படாது. அனைத்து உறுப்பினர்களுக்கும் சீட்டு முடிவிலேயே இறுதிப் பணம் வழங்கப்படும்',
            'Every payment receipt above is digitally signed on the member\'s phone and protected against unauthorised edits or deletion' =>
                'மேலுள்ள ஒவ்வொரு ரசீதும் உறுப்பினரின் கைபேசியில் உறுதிசெய்யப்பட்டு மாற்ற முடியாதபடி பாதுகாக்கப்பட்டுள்ளது',

            // Table Columns & Fields
            'Member' => 'உறுப்பினர்',
            'Member:' => 'உறுப்பினர்:',
            'Organiser' => 'அமைப்பாளர்',
            'Participation Status:' => 'உறுப்பினர் நிலை:',
            'Group Rules:' => 'சீட்டு விதிகள்:',
            'Group Term:' => 'சீட்டு காலம்:',
            'Statement Type:' => 'பட்டியல் வகை:',
            'Final End-of-Agreement Payout Statement' => 'இறுதிப் பட்டுவாடா பட்டியல்',
            'Expected Payout Statement' => 'எதிர்பார்க்கப்படும் பட்டுவாடா பட்டியல்',
            'Request Status:' => 'விண்ணப்ப நிலை:',
            'Submitted On:' => 'அனுப்பிய தேதி:',
            'Member\'s Reason:' => 'உறுப்பினரின் காரணம்:',
            'Reviewed By:' => 'சரிபார்த்தவர்:',
            'Organiser Note:' => 'அமைப்பாளர் குறிப்பு:',
            'Agreement Rule Applied:' => 'பொருந்தும் சீட்டு விதி:',
            'Explanation:' => 'விளக்கம்:',
            'Item' => 'விவரம்',
            'Amount' => 'தொகை',
            'Paid' => 'கட்டியது',
            'Remaining Unpaid' => 'கட்ட வேண்டிய மீதி',
            'Remaining Balance' => 'மீதித் தொகை',
            'Balance Left' => 'மீதித் தொகை',
            'Outstanding Balance' => 'கட்ட வேண்டிய மீதி',
            'Expected Total' => 'மொத்தம் சேர வேண்டியது',
            'Collected So Far' => 'இதுவரை சேர்ந்தது',
            'Collected' => 'சேர்ந்தது',
            'Late Fees' => 'தாமதக் கட்டணம்',
            'Late Fee' => 'தாமதக் கட்டணம்',
            'Penalty' => 'அபராதம்',
            'Penalties' => 'அபராதங்கள்',
            'Final Payout' => 'இறுதிப் பணம்',
            'Expected Payout' => 'எதிர்பார்க்கும் பணம்',
            'Receipt #' => 'ரசீது #',
            'Date' => 'தேதி',
            'Due Date' => 'கெடு தேதி',
            'Paid Date' => 'கட்டிய தேதி',
            'Status' => 'நிலை',
            'Period' => 'தவணை',
            'Rule' => 'விதி',
            'Reason' => 'காரணம்',
            'Type' => 'வகை',
            'Role' => 'பங்கு',
            'Progress' => 'முன்னேற்றம்',
            'Overdue' => 'தாமதம்',
            'Due Now' => 'இப்போது கட்ட வேண்டியது',
            'Upcoming' => 'வரவிருப்பது',
            'Paid on Time (Verified)' => 'நேரத்திற்குக் கட்டியது (சரிபார்த்தது)',
            'Paid Late (Verified)' => 'தாமதமாகக் கட்டியது (சரிபார்த்தது)',
            'Paid on Time' => 'நேரத்திற்குக் கட்டியது',
            'Paid Late' => 'தாமதமாகக் கட்டியது',
            'No payments recorded yet.' => 'இன்னும் எந்தப் பணமும் பதிவாகவில்லை.',
            'No contributions recorded yet.' => 'இன்னும் எந்தப் பணமும் பதிவாகவில்லை.',
            'No records to display.' => 'காட்ட எந்தப் பதிவுகளும் இல்லை.',
            'Active' => 'நடப்பில் உள்ளது',
            'Completed' => 'முடிந்தது',
            'Ended' => 'முடிந்தது',
            'Exited' => 'வெளியேறினார்',
            'Paused' => 'நிறுத்தப்பட்டது',
            'Defaulted' => 'தவறியவர்',
            'Approved' => 'ஏற்கப்பட்டது',
            'Declined' => 'மறுக்கப்பட்டது',
            'Cancelled' => 'ரத்து செய்யப்பட்டது',
            'Waiting for Review' => 'பரிசீலனையில்',
            'Unpaid' => 'கட்டாதது',
            'Waived' => 'தள்ளுபடி',
            'Cleared' => 'கட்டி முடித்தது',
            'Paid / Cleared' => 'கட்டி முடித்தது',
            'This Month vs. Last Month' => 'இந்த மாதம் vs கடந்த மாதம்',
            'Expected vs. Collected' => 'சேர வேண்டியது vs சேர்ந்தது',
            'Missed & Overdue Payments' => 'தவறிய மற்றும் தாமதமான தவணைகள்',
            'Member-Wise Payment History' => 'உறுப்பினர் வாரியான பண விவரம்',
            'Payout & Settlement Summary' => 'இறுதிப் பட்டுவாடா சுருக்கம்',
            'Collection Rate' => 'வசூல் சதவீதம்',
            'On-Time Rate' => 'நேரத்திற்குக் கட்டிய சதவீதம்',
            'Completed Contributions' => 'கட்டி முடித்த தவணைகள்',
            'Total Paid Contributions' => 'இதுவரை கட்டிய மொத்தப் பணம்',
            'Final Payout at Term End' => 'முடிவில் கைக்குக் கிடைக்கும் பணம்',
            'Early-Exit Penalty' => 'இடையில் வெளியேறும் அபராதம்',
            'Kept in Group Pool' => 'குழுவில் நிறுத்தப்பட்ட பணம்',
            'Final Settlement Amount' => 'இறுதித் தீர்வுத் தொகை',
            'Low Risk' => 'குறைந்த இழப்பு',
            'Medium Risk' => 'மிதமான இழப்பு',
            'High Risk' => 'அதிக இழப்பு',
            'Advantages' => 'நன்மைகள்',
            'Disadvantages' => 'குறைபாடுகள்',
            'Fairness' => 'நியாயத்தன்மை',
            'Group Shortfall' => 'குழுப் பணப் பற்றாக்குறை',
            'Percentage of unpaid amount' => 'கட்டாத தொகையில் ஒரு சதவீதம்',
            'Percentage of total Seettu' => 'மொத்த சீட்டுத் தொகையில் ஒரு சதவீதம்',
            'Flat: one period contribution' => 'ஒரு தவணைத் தொகை',
            'Early exit:' => 'இடையில் வெளியேறல்:',
            'Month' => 'மாதம்',
            'Week' => 'வாரம்',
            'Day' => 'நாள்',
        ];
    }

    private static function taPatterns(): array
    {
        return [
            ['/Group Members \((\d+)\)/', fn ($m) => "குழு உறுப்பினர்கள் ({$m[1]})"],
            ['/Completed Contributions \((\d+) of (\d+)\)/', fn ($m) => "கட்டி முடித்த தவணைகள் ({$m[1]} / {$m[2]})"],
            ['/Group Rules \(Version (\d+)\):/', fn ($m) => "சீட்டு விதிகள் (பதிப்பு {$m[1]}):"],
            ['/Late fee ([0-9.]+)% after (\d+) grace day\(s\)/', fn ($m) => "{$m[2]} சலுகை நாட்களுக்குப் பிறகு {$m[1]}% தாமதக் கட்டணம்"],
            ['/\((\d+) protected record\(s\) on file\)/', fn ($m) => "({$m[1]} பாதுகாக்கப்பட்ட பதிவுகள் உள்ளன)"],
            ['/(\d{4}-\d{2}-\d{2}) to (\d{4}-\d{2}-\d{2})/', fn ($m) => "{$m[1]} முதல் {$m[2]} வரை"],
            ['/Generated on ([0-9:\-\s]+)/', fn ($m) => "தயாரிக்கப்பட்ட தேதி: {$m[1]}"],
            ['/\bMonth (\d+) of (\d+)\b/', fn ($m) => "மாதம் {$m[1]} / {$m[2]}"],
            ['/\bWeek (\d+) of (\d+)\b/', fn ($m) => "வாரம் {$m[1]} / {$m[2]}"],
            ['/\bDay (\d+) of (\d+)\b/', fn ($m) => "நாள் {$m[1]} / {$m[2]}"],
            ['/\bMonth (\d+)\b/', fn ($m) => "மாதம் {$m[1]}"],
            ['/\bWeek (\d+)\b/', fn ($m) => "வாரம் {$m[1]}"],
            ['/\bDay (\d+)\b/', fn ($m) => "நாள் {$m[1]}"],
            ['/\b(\d+) months\b/', fn ($m) => "{$m[1]} மாதங்கள்"],
            ['/\b(\d+) weeks\b/', fn ($m) => "{$m[1]} வாரங்கள்"],
            ['/\b(\d+) days\b/', fn ($m) => "{$m[1]} நாட்கள்"],
            ['/\bMonth #/', fn () => 'மாதம் #'],
            ['/\bWeek #/', fn () => 'வாரம் #'],
            ['/\bDay #/', fn () => 'நாள் #'],
            ['/Paid money refunded minus penalty at term end/', fn () => 'அபராதம் கழித்து மீதிப் பணம் முடிவில் திருப்பித் தரப்படும்'],
            ['/Paid money kept by group/', fn () => 'கட்டிய பணம் குழுவிற்கே சேரும்'],
        ];
    }
}
