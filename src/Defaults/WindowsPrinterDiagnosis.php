<?php

namespace Rishadblack\SyllooPosCore\Defaults;

use Illuminate\Support\Facades\Process;
use Rishadblack\SyllooPosCore\Contracts\PrinterDiagnosis;
use RuntimeException;

/**
 * The printers as Windows sees them (the PC till, the default): one read-only PowerShell call for the spooler, the
 * printers with driver, port and state, the ports, the drivers, the jobs waiting (never their document names), the
 * printers plugged in by USB and the print errors Windows wrote down. The till waits for it, so slow questions (every
 * device, every installed program) are not asked.
 */
class WindowsPrinterDiagnosis implements PrinterDiagnosis
{
    public const TIMEOUT_SECONDS = 25;

    public function read(): array
    {
        $result = Process::timeout(self::TIMEOUT_SECONDS)
            ->run(['powershell', '-NoProfile', '-NonInteractive', '-ExecutionPolicy', 'Bypass', '-EncodedCommand', base64_encode(mb_convert_encoding(self::script(), 'UTF-16LE', 'UTF-8'))]);

        $sections = self::sections($result->output());

        if ($sections === []) {
            throw new RuntimeException('Windows did not answer: '.mb_substr(trim(mb_scrub($result->errorOutput())), 0, 300));
        }

        return $sections;
    }

    /**
     * A RAW job through the Windows print spooler, as the drawer kick is sent: ESC @, the lines, and a feed.
     */
    public function printText(string $text, ?string $printer): ?bool
    {
        $lines = (string) preg_replace('/[^\x20-\x7E\n]/', '?', str_replace("\r", '', $text));

        return (new WindowsRawDrawerKick)->kick(array_values((array) unpack('C*', "\x1B@".$lines."\n\n\n\n\n\n")), $printer);
    }

    /**
     * The script's output, cut at its `=== key` lines.
     *
     * @return array<string, string>
     */
    protected static function sections(string $output): array
    {
        $parts = preg_split('/^=== ([a-z_]{1,40})[ \t]*$/m', str_replace("\r", '', mb_scrub($output)), -1, PREG_SPLIT_DELIM_CAPTURE) ?: [];
        $sections = [];

        for ($i = 1; $i + 1 < count($parts); $i += 2) {
            $text = trim((string) preg_replace('/[ \t]+$/m', '', $parts[$i + 1]));
            $sections[$parts[$i]] = $text === '' ? 'None.' : $text;
        }

        // Windows names the document and the person who printed it in its messages; support needs neither.
        if (isset($sections['windows_errors'])) {
            $sections['windows_errors'] = (string) preg_replace('/^(The document ).*?, owned by .*?, /m', '$1', $sections['windows_errors']);
        }

        return $sections;
    }

    protected static function script(): string
    {
        return <<<'PS'
$ErrorActionPreference = 'Stop'
$ProgressPreference = 'SilentlyContinue'
[Console]::OutputEncoding = New-Object System.Text.UTF8Encoding $false
function Part([string]$key, [scriptblock]$read) {
    [Console]::WriteLine("=== $key")
    try { [Console]::WriteLine((& $read | Out-String -Width 220).Trim()) } catch { [Console]::WriteLine('Could not read: ' + $_.Exception.Message) }
}
$printers = @()
try { $printers = @(Get-Printer) } catch { }
Part 'windows' { $os = Get-CimInstance Win32_OperatingSystem; "$($os.Caption) $($os.Version), started $($os.LastBootUpTime.ToString('yyyy-MM-dd HH:mm'))"; "Print Spooler: $((Get-Service Spooler).Status)" }
Part 'device' {
    $os = Get-CimInstance Win32_OperatingSystem; $pc = Get-CimInstance Win32_ComputerSystem
    "Computer: $($pc.Manufacturer) $($pc.Model)"
    "Memory: $([Math]::Round($os.TotalVisibleMemorySize / 1MB, 1)) GB, free $([Math]::Round($os.FreePhysicalMemory / 1MB, 1)) GB"
    "Time zone: $([TimeZoneInfo]::Local.Id)"
    Add-Type -AssemblyName System.Windows.Forms
    [System.Windows.Forms.Screen]::AllScreens | ForEach-Object { "Screen: $($_.Bounds.Width) x $($_.Bounds.Height)$(if ($_.Primary) { ' (main)' })" }
}
Part 'printers' {
    $state = @{}
    Get-CimInstance Win32_Printer | ForEach-Object { $state[$_.Name] = $_ }
    $printers | ForEach-Object { $s = $state[$_.Name]; [pscustomobject]@{ Name = $_.Name; Driver = $_.DriverName; Port = $_.PortName; Status = $_.PrinterStatus; Jobs = $_.JobCount; Default = $s.Default; UseOffline = $s.WorkOffline; ErrorState = $s.DetectedErrorState; KeepsJobs = $_.KeepPrintedJobs } } | Format-List
}
Part 'print_jobs' { $printers | Where-Object JobCount -gt 0 | ForEach-Object { Get-PrintJob -PrinterName $_.Name -ErrorAction SilentlyContinue } | Select-Object -First 20 | Format-Table PrinterName, Id, JobStatus, TotalPages, Size, SubmittedTime -AutoSize }
Part 'ports' { Get-PrinterPort | Where-Object { $_.Name -notmatch '^(COM|LPT)\d' } | Format-Table @{ n = 'Port'; e = { $_.Name.Substring(0, [Math]::Min(40, $_.Name.Length)) } }, Description, PortMonitor, PrinterHostAddress -AutoSize }
Part 'usb_printers' { Get-CimInstance Win32_PnPEntity -Filter "PNPDeviceID LIKE 'USBPRINT%'" | Format-Table Name, Status, PNPDeviceID -AutoSize }
Part 'drivers' { $used = $printers.DriverName; Get-PrinterDriver | Where-Object { $used -contains $_.Name } | Format-Table Name, Manufacturer, MajorVersion, @{ n = 'File'; e = { Split-Path $_.DataFile -Leaf } } -AutoSize }
Part 'windows_errors' {
    try { $events = @(Get-WinEvent -FilterHashtable @{ LogName = 'Microsoft-Windows-PrintService/Admin'; StartTime = (Get-Date).AddDays(-14) } -MaxEvents 15) } catch { if ($_.FullyQualifiedErrorId -like 'NoMatchingEventsFound*') { return }; throw }
    $events | ForEach-Object { "$($_.TimeCreated.ToString('yyyy-MM-dd HH:mm')) [$($_.Id)]"; ($_.Message -replace '\s+', ' ') }
}
PS;
    }
}
