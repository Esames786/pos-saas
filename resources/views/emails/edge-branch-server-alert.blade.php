<!DOCTYPE html>
<html lang="en">
<head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"></head>
<body style="margin:0;background:#f4f6fb;font-family:Segoe UI,Arial,sans-serif;color:#1f2937;">
  <div style="max-width:560px;margin:0 auto;padding:24px;">
    <div style="background:#16284a;color:#fff;border-radius:14px 14px 0 0;padding:20px 28px;">
      <div style="font-size:18px;font-weight:700;color:#e9c869;">{{ $brand }}</div>
      <div style="font-size:13px;color:#cbd5e1;margin-top:2px;">{{ $businessName }} · {{ $branchName }}</div>
    </div>
    <div style="background:#fff;border:1px solid #e5e7eb;border-top:0;border-radius:0 0 14px 14px;padding:24px 28px;">
      @if($kind === 'silent')
        <p style="margin:0 0 12px;font-size:16px;font-weight:700;">The Branch Server of {{ $branchName }} is silent since {{ $sinceText }}.</p>
        <p style="margin:0 0 12px;">It has not sent any message to the Cloud since then. While it is silent, the Online POS of this branch may stop taking payments, to keep the sales safe.</p>
        <p style="margin:0 0 12px;"><strong>What to do:</strong> switch on the Branch Server PC and check its internet. If the PC is broken, open Offline Edge and press <strong>Detach</strong>, so the Online POS keeps selling.</p>
        <p style="margin:0 0 16px;color:#475569;">Branch Server PC on karein aur internet check karein. PC kharab ho to Offline Edge page par Detach dabayein.</p>
      @elseif($kind === 'sick')
        <p style="margin:0 0 12px;font-size:16px;font-weight:700;">The Branch Server of {{ $branchName }} is sick since {{ $sinceText }}: its own database has a problem.</p>
        @if($reason)
          <p style="margin:0 0 12px;color:#475569;">It says: {{ $reason }}</p>
        @endif
        <p style="margin:0 0 12px;">The Online POS keeps selling. Offline selling is not safe until the Branch Server is fixed.</p>
        <p style="margin:0 0 12px;"><strong>What to do:</strong> leave the Branch Server PC switched on. It tries to repair itself. If it is still sick after 30 minutes, call {{ $brand }} support.</p>
        <p style="margin:0 0 16px;color:#475569;">Online POS chalta rahega. PC on rehne dein, yeh khud theek hone ki koshish karta hai.</p>
      @else
        <p style="margin:0 0 12px;font-size:16px;font-weight:700;">The Branch Server of {{ $branchName }} is back to normal.</p>
        <p style="margin:0 0 12px;">It is sending messages again and its database is fine. Nothing to do.</p>
        <p style="margin:0 0 16px;color:#475569;">Sab theek hai, kuch karne ki zaroorat nahin.</p>
      @endif

      @if($pageUrl)
        <p style="text-align:center;margin:0 0 8px;">
          <a href="{{ $pageUrl }}" style="display:inline-block;background:#e9c869;color:#11203f;font-weight:700;text-decoration:none;padding:10px 22px;border-radius:9px;">Open Offline Edge</a>
        </p>
        <p style="margin:0;font-size:12px;word-break:break-all;color:#94a3b8;">{{ $pageUrl }}</p>
      @endif
    </div>
  </div>
</body>
</html>
