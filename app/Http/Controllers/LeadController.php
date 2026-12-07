<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\Lead;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response;

class LeadController extends Controller
{
    /**
     * Deduplicate a collection of leads so that double submissions
     * or step1/step2 fragments are cleanly consolidated.
     *
     * @param  Collection<int, Lead>  $leads
     * @return Collection<int, Lead>
     */
    public static function deduplicateCollection(Collection $leads): Collection
    {
        $groups = [];

        foreach ($leads as $lead) {
            $key = null;
            $contact = (string) ($lead->contact ?? '');
            $suffix = self::normalizedContact($contact, $lead->contact_type ?? 'wa');

            // Prioritize Event + Contact match (so Step 1 and Step 2 of same event always match)
            if (! empty($lead->event_id) && ! empty($suffix)) {
                $key = "event:{$lead->event_id}:{$suffix}";
            } elseif (! empty($lead->event_title) && ! empty($suffix)) {
                $key = "event_title:{$lead->event_title}:{$suffix}";
            } elseif (! empty($lead->demo_account_number) && strlen((string) $lead->demo_account_number) >= 4) {
                $key = 'demo:'.trim((string) $lead->demo_account_number).':'.$suffix;
            } elseif (! empty($suffix) && ! empty($lead->name) && $lead->name !== '-') {
                $key = "lead:{$suffix}:".strtolower(trim((string) $lead->name));
            } else {
                $key = "id:{$lead->id}";
            }

            if (! isset($groups[$key])) {
                $groups[$key] = $lead;
            } else {
                $current = $groups[$key];
                $preferNew = false;

                // Prefer the record that has demo account number or screenshot
                if (empty($current->demo_account_number) && ! empty($lead->demo_account_number)) {
                    $preferNew = true;
                } elseif (empty($current->screenshot_real_account) && ! empty($lead->screenshot_real_account)) {
                    $preferNew = true;
                }

                if ($preferNew) {
                    if (empty($lead->notes) && ! empty($current->notes)) {
                        $lead->notes = $current->notes;
                    }
                    $groups[$key] = $lead;
                } else {
                    if (empty($current->demo_account_number) && ! empty($lead->demo_account_number)) {
                        $current->demo_account_number = $lead->demo_account_number;
                    }
                    if (empty($current->demo_investor_password) && ! empty($lead->demo_investor_password)) {
                        $current->demo_investor_password = $lead->demo_investor_password;
                    }
                    if (empty($current->screenshot_real_account) && ! empty($lead->screenshot_real_account)) {
                        $current->screenshot_real_account = $lead->screenshot_real_account;
                    }
                    if (empty($current->screenshot_transfer) && ! empty($lead->screenshot_transfer)) {
                        $current->screenshot_transfer = $lead->screenshot_transfer;
                    }
                }
            }
        }

        // Pass 2: Deduplicate any records sharing the same demo account number
        $final = [];
        $seenDemoAccounts = [];

        foreach ($groups as $lead) {
            $demoAcc = ! empty($lead->demo_account_number) && strlen((string) $lead->demo_account_number) >= 4
                ? trim((string) $lead->demo_account_number)
                : null;

            if ($demoAcc) {
                $accountKey = ($lead->event_id ?? $lead->event_title ?? '').':'.self::normalizedContact($lead->contact, $lead->contact_type).':'.$demoAcc;
                if (isset($seenDemoAccounts[$accountKey])) {
                    continue; // Skip duplicate demo account
                }
                $seenDemoAccounts[$accountKey] = true;
            }

            $final[] = $lead;
        }

        return collect($final);
    }

    public function index(): JsonResponse
    {
        $rawLeads = self::withEvidenceLinks(Lead::forAdminListing()->orderBy('created_at', 'desc')->get());
        $leads = self::deduplicateCollection($rawLeads);

        return response()->json($leads->values());
    }

    /**
     * @param  Collection<int, Lead>  $leads
     * @return Collection<int, Lead>
     */
    public static function withEvidenceLinks(Collection $leads): Collection
    {
        return $leads->each(function (Lead $lead): void {
            $lead->screenshot_real_account = $lead->has_real_account_evidence
                ? (self::existingEvidenceUrl($lead->real_account_evidence_url) ?? route('leads.evidence', ['id' => $lead->id, 'type' => 'real-account'], false))
                : null;
            $lead->screenshot_transfer = $lead->has_transfer_evidence
                ? (self::existingEvidenceUrl($lead->transfer_evidence_url) ?? route('leads.evidence', ['id' => $lead->id, 'type' => 'transfer'], false))
                : null;
            unset($lead->has_real_account_evidence, $lead->has_transfer_evidence, $lead->real_account_evidence_url, $lead->transfer_evidence_url);
        });
    }

    private static function existingEvidenceUrl(?string $value): ?string
    {
        if ($value && (
            preg_match('~^/(?:storage/|api/leads/)[^\s]*$~', $value) ||
            (filter_var($value, FILTER_VALIDATE_URL) && in_array(parse_url($value, PHP_URL_SCHEME), ['http', 'https'], true))
        )) {
            return $value;
        }

        return null;
    }

    public function evidence(string $id, string $type): Response
    {
        $column = match ($type) {
            'real-account' => 'screenshot_real_account',
            'transfer' => 'screenshot_transfer',
            default => abort(404),
        };
        $value = Lead::findOrFail($id, ['id', $column])->getAttribute($column);

        abort_unless(is_string($value) && preg_match('/^data:image\/(png|jpe?g|webp|gif);base64,(.+)$/s', $value, $matches), 404);
        $content = base64_decode($matches[2], true);
        abort_if($content === false, 404);
        $image = @getimagesizefromstring($content);
        abort_unless($image !== false && in_array($image['mime'], ['image/png', 'image/jpeg', 'image/webp', 'image/gif'], true), 404);

        return response($content, 200, [
            'Content-Type' => $image['mime'],
            'Content-Disposition' => 'inline',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'id' => 'nullable|string|max:100',
            'name' => 'required|string|max:100',
            'contactType' => 'nullable|string|in:wa,telegram,email',
            'contact_type' => 'nullable|string|in:wa,telegram,email',
            'contact' => 'required|string|max:100',
            'email' => 'nullable|email|max:255',
            'level' => 'nullable|string|max:50',
            'source' => 'nullable|string|max:100',
            'notes' => 'nullable|string|max:2000',
            'eventId' => 'nullable|string|max:100',
            'event_id' => 'nullable|string|max:100',
            'eventTitle' => 'nullable|string|max:255',
            'event_title' => 'nullable|string|max:255',
            'hasAccount' => 'nullable|string|in:sudah,belum',
            'has_account' => 'nullable|string|in:sudah,belum',
            'demoAccountNumber' => 'nullable|string|max:50',
            'demo_account_number' => 'nullable|string|max:50',
            'demoInvestorPassword' => 'nullable|string|max:50',
            'demo_investor_password' => 'nullable|string|max:50',
            'screenshotRealAccount' => 'nullable|string|max:7000000',
            'screenshot_real_account' => 'nullable|string|max:7000000',
            'screenshotTransfer' => 'nullable|string|max:7000000',
            'screenshot_transfer' => 'nullable|string|max:7000000',
        ]);

        $providedId = $request->filled('id') ? strip_tags(trim($request->input('id'))) : null;
        $name = strip_tags(trim($validated['name']));
        $contactType = $request->input('contactType') ?? $request->input('contact_type') ?? 'wa';
        $contact = strip_tags(trim($validated['contact']));
        $email = $validated['email'] ?? null;
        $eventId = $request->input('eventId') ?? $request->input('event_id');
        $eventTitle = $request->filled('eventTitle') || $request->filled('event_title')
            ? strip_tags($request->input('eventTitle') ?? $request->input('event_title'))
            : null;
        $hasAccount = $request->input('hasAccount') ?? $request->input('has_account');
        $demoAcc = $request->filled('demoAccountNumber') || $request->filled('demo_account_number')
            ? strip_tags(trim($request->input('demoAccountNumber') ?? $request->input('demo_account_number')))
            : null;
        $demoPass = $request->filled('demoInvestorPassword') || $request->filled('demo_investor_password')
            ? strip_tags(trim($request->input('demoInvestorPassword') ?? $request->input('demo_investor_password')))
            : null;
        $screenshotReal = $request->input('screenshotRealAccount') ?? $request->input('screenshot_real_account');
        $screenshotTransfer = $request->input('screenshotTransfer') ?? $request->input('screenshot_transfer');
        $level = $request->filled('level') ? strip_tags(trim($request->input('level'))) : 'Pemula';
        $source = $request->filled('source') ? strip_tags(trim($request->input('source'))) : 'Website';
        $notes = $request->filled('notes') ? strip_tags(trim($request->input('notes'))) : null;
        $ownedLeadIds = $request->session()->get('submitted_lead_ids', []);

        // Check for existing lead to prevent duplicate records
        $existingLead = null;

        // 1. Check by explicit ID if provided
        if (! empty($providedId)) {
            $existingLead = Lead::find($providedId);
            if (! $existingLead) {
                $altId = str_starts_with($providedId, 'lead-') ? substr($providedId, 5) : 'lead-'.$providedId;
                $existingLead = Lead::find($altId);
            }

            if ($existingLead && (
                (! $request->user() && ! in_array($existingLead->id, $ownedLeadIds, true)) ||
                self::normalizedContact($existingLead->contact, $existingLead->contact_type) !== self::normalizedContact($contact, $contactType) ||
                (! empty($existingLead->event_id) && $existingLead->event_id !== $eventId)
            )) {
                throw ValidationException::withMessages(['id' => 'Pendaftaran tidak cocok dengan kontak atau agenda ini.']);
            }
        }

        // 2. Check by demo account number (if submitted and >= 4 digits)
        if (! $existingLead && ! empty($demoAcc) && strlen($demoAcc) >= 4) {
            $existingLead = Lead::where('demo_account_number', $demoAcc)
                ->where('contact', $contact)
                ->where('event_id', $eventId)
                ->first();
        }

        // 3. Check by Event + Contact (with phone normalization)
        $cleanDigits = preg_replace('/[^0-9]/', '', $contact);
        if (! $existingLead && ! empty($eventId)) {
            $query = Lead::where('event_id', $eventId);

            $existingLead = (clone $query)->where('contact', $contact)->first();

            if (! $existingLead && strlen($cleanDigits) >= 8) {
                $suffix = substr($cleanDigits, -9);
                $existingLead = (clone $query)->where('contact', 'like', "%{$suffix}%")->get()
                    ->first(fn (Lead $lead): bool => self::normalizedContact($lead->contact, $lead->contact_type) === self::normalizedContact($contact, $contactType));
            }
        }

        // 4. Check for double submit within 10 minutes for same contact & source
        if (! $existingLead && ! empty($contact)) {
            $recentLead = Lead::where('contact', $contact)
                ->where('source', $source)
                ->where('event_id', $eventId)
                ->where('event_title', $eventTitle)
                ->where('created_at', '>=', now()->subMinutes(10))
                ->first();
            if ($recentLead) {
                $existingLead = $recentLead;
            }
        }

        if ($existingLead && ! $request->user() && ! in_array($existingLead->id, $ownedLeadIds, true)) {
            $existingLead = null;
        }

        // If an existing lead is found, update it instead of creating a duplicate
        if ($existingLead) {
            $updateData = [];

            if (! empty($name) && ($existingLead->name === '-' || strlen($name) >= strlen($existingLead->name))) {
                $updateData['name'] = $name;
            }
            if (! empty($contactType)) {
                $updateData['contact_type'] = $contactType;
            }
            if (! empty($contact)) {
                $updateData['contact'] = $contact;
            }
            if ($email !== null) {
                $updateData['email'] = $email;
            }
            if (! empty($eventId)) {
                $updateData['event_id'] = $eventId;
            }
            if (! empty($eventTitle)) {
                $updateData['event_title'] = $eventTitle;
            }
            if (! empty($hasAccount)) {
                $updateData['has_account'] = $hasAccount;
            }
            if (! empty($demoAcc)) {
                $updateData['demo_account_number'] = $demoAcc;
            }
            if (! empty($demoPass)) {
                $updateData['demo_investor_password'] = $demoPass;
            }
            if (! empty($screenshotReal)) {
                $updateData['screenshot_real_account'] = $screenshotReal;
            }
            if (! empty($screenshotTransfer)) {
                $updateData['screenshot_transfer'] = $screenshotTransfer;
            }
            if (! empty($level) && $level !== 'Pemula') {
                $updateData['level'] = $level;
            }
            if (! empty($source) && ($existingLead->source === 'Website' || $source !== 'Website')) {
                $updateData['source'] = $source;
            }
            if (! empty($notes)) {
                $updateData['notes'] = $existingLead->notes && ! str_contains($existingLead->notes, $notes)
                    ? ($existingLead->notes.' | '.$notes)
                    : ($existingLead->notes ?: $notes);
            }
            $updateData['submitted_at'] = now();

            $existingLead->update($updateData);

            AuditLog::create([
                'id' => 'audit-'.Str::uuid(),
                'action' => 'lead_updated',
                'details' => "Lead diperbarui: {$existingLead->name} ({$existingLead->contact})",
                'operator' => 'system',
                'timestamp' => now(),
            ]);

            return response()->json([
                'success' => true,
                'message' => 'Pendaftaran / Lead berhasil diperbarui.',
                'lead' => ['id' => $existingLead->id],
            ], 200);
        }

        // Otherwise create new lead (reusing client ID if provided)
        $id = ! empty($providedId) ? $providedId : ('lead-'.Str::uuid());

        $lead = Lead::create([
            'id' => $id,
            'name' => $name,
            'contact_type' => $contactType,
            'contact' => $contact,
            'email' => $email,
            'level' => $level,
            'source' => $source,
            'submitted_at' => now(),
            'notes' => $notes,
            'event_id' => $eventId,
            'event_title' => $eventTitle,
            'has_account' => $hasAccount,
            'demo_account_number' => $demoAcc,
            'demo_investor_password' => $demoPass,
            'screenshot_real_account' => $screenshotReal,
            'screenshot_transfer' => $screenshotTransfer,
        ]);

        $request->session()->put('submitted_lead_ids', array_slice(array_unique([...$ownedLeadIds, $lead->id]), -100));

        AuditLog::create([
            'id' => 'audit-'.Str::uuid(),
            'action' => 'lead_captured',
            'details' => "Lead baru diterima: {$lead->name} ({$lead->contact}) via {$lead->source}",
            'operator' => 'system',
            'timestamp' => now(),
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Pendaftaran / Lead berhasil disimpan ke database.',
            'lead' => ['id' => $lead->id],
        ], 201);
    }

    public function destroy(string $id): JsonResponse
    {
        $lead = Lead::find($id);
        if (! $lead) {
            $altId = str_starts_with($id, 'lead-') ? substr($id, 5) : 'lead-'.$id;
            $lead = Lead::find($altId);
        }

        if ($lead) {
            $lead->delete();

            return response()->json(['success' => true]);
        }

        return response()->json(['success' => false, 'message' => 'Lead tidak ditemukan'], 404);
    }

    public function clearAll(): JsonResponse
    {
        Lead::truncate();

        return response()->json(['success' => true, 'message' => 'Semua lead berhasil dihapus']);
    }

    public function participants(): JsonResponse
    {
        $rawParticipants = Lead::forAdminListing()->whereNotNull('event_id')
            ->orWhereNotNull('event_title')
            ->orWhereNotNull('demo_account_number')
            ->orWhereNotNull('has_account')
            ->orWhere('source', 'like', '%event%')
            ->orderBy('created_at', 'desc')
            ->get();

        $participants = self::deduplicateCollection(self::withEvidenceLinks($rawParticipants));

        return response()->json($participants->values());
    }

    public function exportXlsx(Request $request): BinaryFileResponse
    {
        $rawParticipants = Lead::forAdminListing()->whereNotNull('event_id')
            ->orWhereNotNull('event_title')
            ->orWhereNotNull('demo_account_number')
            ->orWhereNotNull('has_account')
            ->orWhere('source', 'like', '%event%')
            ->orderBy('created_at', 'desc')
            ->get();

        $participants = self::deduplicateCollection(self::withEvidenceLinks($rawParticipants))->values();

        AuditLog::create([
            'id' => 'audit-'.Str::uuid(),
            'action' => 'participants_exported_xlsx',
            'details' => 'Data partisipan kegiatan diunduh dalam format XLSX',
            'operator' => auth()->user()?->username ?? 'superadmin',
            'timestamp' => now(),
        ]);

        $headers = [
            'No',
            'Nama Peserta',
            'Email Peserta',
            'Kanal Kontak',
            'Nomor Kontak',
            'Sumber Medsos',
            'Event Lomba',
            'Status Akun Trading',
            'Nomor Akun Demo MT5',
            'Investor Password',
            'Bukti Akun Riil',
            'Bukti Transfer',
            'Tanggal Pendaftaran',
            'Catatan',
        ];

        $rows = [];
        foreach ($participants as $index => $p) {
            $hasAccountLabel = $p->has_account === 'sudah' ? 'Sudah Punya Akun' : ($p->has_account === 'belum' ? 'Belum Punya Akun' : '-');
            $realScreenshot = ! empty($p->screenshot_real_account) ? 'Ada Screenshot' : 'Tidak Ada';
            $transferScreenshot = ! empty($p->screenshot_transfer) ? 'Ada Bukti Transfer' : 'Tidak Ada';
            $submittedAt = $p->created_at ? $p->created_at->setTimezone(new \DateTimeZone('Asia/Jakarta'))->format('d/m/Y, H:i') : '-';

            $rows[] = [
                $index + 1,
                $p->name,
                $p->email ?? '-',
                strtoupper($p->contact_type ?? 'WA'),
                $p->contact,
                $p->source ?? '-',
                $p->event_title ?? '-',
                $hasAccountLabel,
                $p->demo_account_number ?? '-',
                $p->demo_investor_password ?? '-',
                $realScreenshot,
                $transferScreenshot,
                $submittedAt,
                $p->notes ?? '',
            ];
        }

        $colWidths = [6, 24, 26, 14, 18, 16, 32, 20, 22, 20, 16, 16, 22, 35];
        $tempPath = tempnam(sys_get_temp_dir(), 'xlsx_partisipan_').'.xlsx';

        self::buildXlsxFile($tempPath, 'Partisipan Kegiatan', $headers, $rows, $colWidths);

        $filename = 'data-partisipan-kegiatan-'.now()->format('Y-m-d').'.xlsx';

        return response()->download($tempPath, $filename, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Cache-Control' => 'no-cache, private',
        ])->deleteFileAfterSend(true);
    }

    /**
     * @param  array<int, string>  $headers
     * @param  array<int, array<int, mixed>>  $rows
     * @param  array<int, int>  $colWidths
     */
    public static function buildXlsxFile(string $filePath, string $sheetName, array $headers, array $rows, array $colWidths = []): void
    {
        $zip = new \ZipArchive;
        if ($zip->open($filePath, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) !== true) {
            throw new \RuntimeException('Gagal membuat berkas XLSX.');
        }

        $contentTypes = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            .'<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            .'<Default Extension="xml" ContentType="application/xml"/>'
            .'<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
            .'<Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>'
            .'<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>'
            .'</Types>';

        $rootRels = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            .'<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'
            .'</Relationships>';

        $workbookRels = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            .'<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/>'
            .'<Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>'
            .'</Relationships>';

        $safeSheetName = htmlspecialchars(mb_substr($sheetName, 0, 31), ENT_XML1, 'UTF-8');
        $workbook = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
            .'<sheets><sheet name="'.$safeSheetName.'" sheetId="1" r:id="rId1"/></sheets>'
            .'</workbook>';

        $styles = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            .'<fonts count="2"><font><sz val="11"/><name val="Calibri"/></font><font><b/><sz val="11"/><color rgb="FFFFFFFF"/><name val="Calibri"/></font></fonts>'
            .'<fills count="3"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill><fill><patternFill patternType="solid"><fgColor rgb="FF0F172A"/></patternFill></fill></fills>'
            .'<borders count="2"><border><left/><right/><top/><bottom/><diagonal/></border><border><left style="thin"><color rgb="FFE2E8F0"/></left><right style="thin"><color rgb="FFE2E8F0"/></right><top style="thin"><color rgb="FFE2E8F0"/></top><bottom style="thin"><color rgb="FFE2E8F0"/></bottom></border></borders>'
            .'<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
            .'<cellXfs count="3">'
            .'<xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/>'
            .'<xf numFmtId="0" fontId="1" fillId="2" borderId="1" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="center" vertical="center" wrapText="1"/></xf>'
            .'<xf numFmtId="0" fontId="0" fillId="0" borderId="1" xfId="0" applyBorder="1" applyAlignment="1"><alignment vertical="center"/></xf>'
            .'</cellXfs>'
            .'</styleSheet>';

        $colsXml = '';
        if (! empty($colWidths)) {
            $colsXml = '<cols>';
            foreach ($colWidths as $idx => $width) {
                $colNum = $idx + 1;
                $colsXml .= '<col min="'.$colNum.'" max="'.$colNum.'" width="'.$width.'" customWidth="1"/>';
            }
            $colsXml .= '</cols>';
        }

        $sheetData = '<sheetData>';
        $sheetData .= '<row r="1" ht="26" customHeight="1">';
        foreach ($headers as $colIdx => $header) {
            $cellRef = self::colLetter($colIdx).'1';
            $sheetData .= '<c r="'.$cellRef.'" t="inlineStr" s="1"><is><t>'.htmlspecialchars((string) $header, ENT_XML1, 'UTF-8').'</t></is></c>';
        }
        $sheetData .= '</row>';

        foreach ($rows as $rowIdx => $row) {
            $rowNum = $rowIdx + 2;
            $sheetData .= '<row r="'.$rowNum.'" ht="20" customHeight="1">';
            foreach ($row as $colIdx => $val) {
                $cellRef = self::colLetter($colIdx).$rowNum;
                if (is_int($val) || is_float($val)) {
                    $sheetData .= '<c r="'.$cellRef.'" s="2"><v>'.$val.'</v></c>';
                } else {
                    $escapedVal = htmlspecialchars((string) $val, ENT_XML1, 'UTF-8');
                    $sheetData .= '<c r="'.$cellRef.'" t="inlineStr" s="2"><is><t>'.$escapedVal.'</t></is></c>';
                }
            }
            $sheetData .= '</row>';
        }
        $sheetData .= '</sheetData>';

        $sheet1 = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            .$colsXml
            .$sheetData
            .'</worksheet>';

        $zip->addFromString('[Content_Types].xml', $contentTypes);
        $zip->addFromString('_rels/.rels', $rootRels);
        $zip->addFromString('xl/_rels/workbook.xml.rels', $workbookRels);
        $zip->addFromString('xl/workbook.xml', $workbook);
        $zip->addFromString('xl/styles.xml', $styles);
        $zip->addFromString('xl/worksheets/sheet1.xml', $sheet1);

        $zip->close();
    }

    private static function colLetter(int $colIndex): string
    {
        $letter = '';
        while ($colIndex >= 0) {
            $letter = chr(($colIndex % 26) + 65).$letter;
            $colIndex = intdiv($colIndex, 26) - 1;
        }

        return $letter;
    }

    private static function normalizedContact(string $contact, string $contactType): string
    {
        if ($contactType !== 'wa') {
            return strtolower(trim($contact));
        }

        $digits = preg_replace('/[^0-9]/', '', $contact);

        return str_starts_with($digits, '0') ? '62'.substr($digits, 1) : $digits;
    }
}
