{{-- KASHIF-CATERING-OPERATOR-UI-1: the printable body, extracted verbatim
     so the single document and the bulk composition render from ONE source and
     can never drift apart. Wrapper markup (html/head/CSS shell) stays with the
     including page. --}}
<div class="doc-meta">
    {{-- Sar ki satar hata di gayi: karobar ka naam (letterhead par pehle se)
         aur "KITCHEN / SERVICE SHEET" ka unwan — dono. Malik ne 11 Oct ko
         parche par nishan laga kar kaha ke ye hata dein.

         Ab is khane me sirf chhapne ka waqt rehta hai (aur jaari-shuda parche
         par release number). Khaali span is liye rakha gaya hai ke `doc-meta`
         `justify-content: space-between` par khara hai — us ke baghair waqt
         baen taraf khisak jata. --}}
    <span></span>
    {{-- KITCHEN-SHEET-OWN-BARE-1 (2 Oct) — client: "preview wali line hata
         do, us ki jagah print time likh do."

         Pehle yahan parche ke BANNE ka waqt aata tha, aur preview par us ke
         saath lafz PREVIEW bhi. Deewar par laga parcha do tareekhein dikha
         raha tha — ek event ki, ek yahan ki — aur bawarchi ko sirf PEHLI se
         kaam hai. Ab yahan sirf CHHAPNE ka waqt hai, saaf lafzon ke saath
         ke ye kya hai.

         Release number rehta hai: wohi ek cheez hai jis se ye parcha apne
         record se milaya ja sakta hai. --}}
    {{-- `dir="ltr"` LAZMI: is satar me Urdu lafz aur Latin tareekh saath
         hain, aur RTL safhe par wo ulti tarteeb me lag kar
         "Oct 2026 6:55 PM 02 · چھپا" ban jati thi. Ye wohi bidi kharabi hai
         jo waqt, miqdaar, maal aur PARTY ke dabbe par pehle pakri ja chuki
         hai — ab paanchwin jagah. Jahan bhi RTL safhe par adad aur harf
         saath likhe jayen, unhe apna LTR khaana chahiye. --}}
    @include('tenant.catering.documents.partials.printed-at', [
        'paPrefix' => $release->exists ? $release->release_no.' · ' : '',
    ])
</div>

{{-- KITCHEN-SHEET-PREVIEW-1 — is parche ka sab se ahem hissa.

     Release se pehle chhapa hua parcha deewar par lag jata hai aur asli parche
     jaisa dikhta hai. Us surat me bawarchi-khane ke paas do sach ho jate hain,
     aur purana wala nazar nahi aata ke purana hai. Is liye preview khud kehta
     hai ke wo kya hai — sar par, aur har safhe par (yehi ghalti draft estimate
     par CAT-DOC-001 me pehle ho chuki hai).

     Shart `! $release->exists` hai, koi alag jhanda nahi: jo release database
     me MEHFOOZ HI NAHI HUI, wo preview hai — aur ye baat ghalat ho hi nahi
     sakti. Ek alag `$preview` variable har naye callerpar dobara sahi likhna
     parta, aur bulk wala raasta usay bhool jata.

     Border aur weight se banaya gaya hai, background se nahi: browser print
     par background rang gira dete hain. --}}
{{-- CATERING-EDIT-AFTER-RELEASE-1 (1 Oct) — PURANA PARCHA khud bolay.

     Quotation ab release ke baad bhi badal sakti hai. Jo parcha pehle nikal
     chuka, wo us tabdeeli ko nahi jaanta — aur bawarchi screen nahi dekhta,
     wo deewar par laga hua kaghaz dekhta hai. Is liye kaghaz KHUD kehta hai
     ke us ke baad sauda badla hai.

     Wohi dalil preview wale band ki hai jo neeche likhi hai: bawarchi-khane
     ke paas do sach ho jayen aur purana wala nazar na aaye — yehi sab se
     khatarnak surat hai. --}}
@if($release->exists && $release->catering_estimate_id
    && $release->event?->currentEstimate
    && $release->catering_estimate_id !== $release->event->currentEstimate->id)
    <div class="preview-band">
        <strong>{{ $t('QUOTATION CHANGED AFTER THIS SHEET', 'یہ پرچہ نکلنے کے بعد سودا بدلا ہے') }}</strong>
        <span>{{ $t('check the current quotation', 'موجودہ کوٹیشن دیکھ لیں') }}</span>
    </div>
@endif
{{-- PREVIEW WALA BAND HATA DIYA GAYA — malik ka faisla, 11 October.

     Wo band is liye lagaya gaya tha ke bawarchi-khane ke paas DO SACH na ho
     jayen: ek preview deewar par laga rahe aur asli parcha baad me aaye, aur
     dono ek jaise dikhein. Malik ne dekh kar kaha: hata do.

     Wo khatra khatm nahi hua, bas ab us ki nishani CHHOTI hai: jaari-shuda
     parche par upar RELEASE NUMBER chhapta hai, preview par nahi
     (`printed-at` ka `paPrefix` dekho). Jo farq pehle poori satar se saaf
     tha, wo ab ek adad ke hone ya na hone se bata chalta hai.

     Doosra band — "QUOTATION CHANGED AFTER THIS SHEET" — JAAN BUJH KAR rakha
     gaya hai. Wo alag baat kehta hai (parcha nikalne ke BAAD sauda badla) aur
     malik ne us par nishan nahi lagaya tha. --}}

{{-- KITCHEN-SHEET-A5-1 (27 Sep, doosra daur) — sar purane software ki
     tarteeb par.

     Pehli koshish me sab kuch OOPER thoos diya tha: pata, dono waqt, SERVICE,
     venue, PAX. Do kharabiyan hui jo malik ne foran pakar lin — sar itna
     bhari ho gaya ke ek safhe par sirf 10 satrein bachin (purane parche par
     14 aati hain), aur label apni value se chipak gaye ("12:00 PMSERVE").

     Ab wohi tarteeb jo purana software barson se chala raha hai, aur jise
     bawarchi-khana parhna jaanta hai:
        OOPER  →  booking no · GRAAHAK KA NAAM (bara) · phone · tareekh
        BEECH  →  khana
        NEECHE →  SERVICE + waqt (baayen), pata/venue (dayen)

     Sar me sirf wo jo pehli nazar me chahiye. Baqi sab neeche, jahan purane
     parche par hai. --}}
<div class="head">
    <div class="h-l">
        <div class="bno">{{ $snapshot['event_no'] ?? '' }}</div>
        @if(!empty($snapshot['event_type']))<div class="etype">{{ $snapshot['event_type'] }}</div>@endif
    </div>
    <div class="h-c">
        <div class="customer">
            @if($isUr && !empty($snapshot['customer_name_ur']))
                <span class="ur">{{ $snapshot['customer_name_ur'] }}</span>
            @else
                {{ $snapshot['customer_name'] ?? '' }}
                @if($isBoth && !empty($snapshot['customer_name_ur']))
                    <span class="ur"> — {{ $snapshot['customer_name_ur'] }}</span>
                @endif
            @endif
        </div>
        @if(!empty($snapshot['customer_phone']))
            <div class="phone" dir="ltr">{{ $snapshot['customer_phone'] }}</div>
        @endif
    </div>
    <div class="h-r">
        {{-- PAX yahan se hata diya gaya (malik, 27 Sep): bawarchi khane ki
             GINTI se kaam karta hai — har dish ke saamne us ki apni miqdaar
             likhi hai — mehmaanon ki ginti se nahi. Wo adad quotation ka hai,
             is parche ka nahi. --}}
        <div class="edate">{{ \Carbon\Carbon::parse($snapshot['event_date'])->format('D, d M Y') }}</div>
    </div>
</div>

{{-- KITCHEN-SHEET-NO-STATIONS-1: ONE table, the lines in their own order.
     This used to group by production_station and head each group with a black
     bar. The owner asked for the bars to go, and the grouping goes with them —
     several tables each repeating the same header for no stated reason reads
     worse than the bars did. The station is still recorded on the line; it is
     simply not this sheet's business.

     CATERING-COURSE-ORDER-1 (21 Sep) course ki tarteeb wapas laata hai, magar
     us shikayat ko dohraye baghair jo upar likhi hai. Wo aitraaz GROUPING par
     nahi tha — wo KAALI PATTI par tha aur un ALAG TABLES par jo har baar wohi
     header dobara chhapti thin. Is liye:
       • table ab bhi EK hi hai, header ek hi baar,
       • course ka unwaan usi tbody ke andar ek halki patti hai, kaali nahi,
       • aur us patti par `break-after: avoid` hai taake unwaan safhe ke
         aakhir me akela na reh jaye jab ke us ka khana agle safhe par ho.
     Tarteeb `categories.sort_order` se aati hai — wohi class jo customer ki
     quotation chalati hai, is liye dono kaghaz hamesha ek jaise hain. --}}
{{-- DO baatein yahan sikhi gayin, dono ne is file ko chupke se toda:

     1. Is Laravel par PHP ki INLINE shakl — yani parentheses wali — toota hua
        PHP deti hai. Wo `<?php` khol kar expression ko literal chhod deti hai
        aur band karne wala tag likhti hi nahi, jis se neeche ke tamam loop
        saada text ban jate hain. Isi liye yahan hamesha block shakl
        (open/close) hai. Generated PHP lint kiya gaya — 450 views, 0 kharab.

     2. Blade statements ko comments se PEHLE compile karta hai, is liye comment
        ke ANDAR likha hua directive bhi asli directive ki tarah chal jata hai.
        Sirf tashreeh ke liye ek directive ka naam likhne se hi ye file compile
        hona band ho gayi thi. Is liye upar ki saari baatein lafzon me hain,
        misaal ki shakl me nahi. --}}
{{-- KITCHEN-SHEET-NO-COURSE-HEADINGS-1 (26 Sep) — TARTEEB rahi, UNWAAN gaye.

     18 Sep ko course ke unwaan is dalil par daale gaye the ke bawarchi
     course-dar-course pakata hai. Malik ne 26 Sep ko wo dalil rad kar di:
     "category hata do, need nahi, aur space aa jayega" — do khanon wale sheet
     par do pattiyan aa rahi thin, aur jagah wahi cheez kha rahi thi jis ki
     shikayat thi.

     TARTEEB PAR KOI ASAR NAHI. Khane ab bhi usi silsile me chhapte hain jo
     client ne 21 Sep ko maanga tha (starter → biryani → gravy → BBQ → …), is
     liye groups() ki jagah sort() — wohi helper, wohi tarteeb, sirf sar-naame
     nahi. Estimate ka kaghaz pehle se yehi karta hai. --}}
@php
    $orderedLines = \App\Support\Catering\CourseOrder::sort($release->lines);
@endphp
    <table class="items">
        <thead>
            <tr>
                <th class="sr" style="width: 5%;">#</th>
                <th class="num" style="width: 16%;">{{ $t("Qty", "مقدار") }}</th>
                {{-- Item par chaurai AB LIKHI HUI hai (42%), pehle ye baqi sab ke baad
                     bachi hui jagah leta tha. Malik ne 42% maanga; teen fisad un do
                     khaanon se liye gaye jin ka content is daur me chhota hua —
                     Party/Own (label ab 11px) aur Done. Qty aur Instructions waise
                     hi hain, is liye un se kuch nahi liya gaya.
                     Jama: 5 + 16 + 42 + 19 + 13 + 5 = 100.

                     KITCHEN-SHEET-FIT-10-1 (26 Nov): Item 42 -> 48%, chhe
                     fisad Instructions se (19 -> 13%). Hidayat aksar khali
                     hoti hai aur lambi ho to neeche lipat jati hai; dish ka
                     naam toot-ne se har baar ek poori Urdu satar lagti thi.
                     Jama: 5 + 16 + 48 + 13 + 13 + 5 = 100. --}}
                <th style="width: 48%;">{{ $t('Item', 'آئٹم') }}</th>
                <th style="width: 13%;">{{ $t("Instructions", "ہدایات") }}</th>
                {{-- KITCHEN-SHEET-A5-1 (teesra daur) — "Done" ka khaana gaya,
                     us ki jagah maal. Malik: "done wali column hatado, us ki
                     jagah part ya own upar neeche dikha do."

                     Tick box ki jagah wo khabar aa gayi jo bawarchi ko kaam
                     se pehle chahiye: maal kis ka hai aur kitna. --}}
                <th class="supply" style="width: 13%;">{{ $t('Party / Own', 'پارٹی / اپنا') }}</th>
                {{-- Tick box wapas, magar ab APNE khaane me — malik: "add new
                     column of checkbox that you remove, also add as separate
                     column". Pehle ye maal ki jagah par tha; ab dono hain. --}}
                <th class="done" style="width: 5%;">{{ $t('Done', 'مکمل') }}</th>
            </tr>
        </thead>
        <tbody>
            @php $sr = 0; @endphp
            @foreach($orderedLines as $line)
            <tr>
                <td class="sr">{{ ++$sr }}</td>
                <td class="num"><span class="qty" dir="ltr">{{ rtrim(rtrim(number_format($line->quantity, 3), '0'), '.') }} {{ $line->unit_code }}</span></td>
                <td>
                    @if($isUr && $line->item_name_ur)
                        <div class="item-ur ur">{{ $line->item_name_ur }}</div>
                    @else
                        <div class="item-name">{{ $line->item_name }}</div>
                        @if($isBoth && $line->item_name_ur)
                            <div class="item-ur ur">{{ $line->item_name_ur }}</div>
                        @endif
                    @endif

                </td>
                {{-- Is khaane me SIRF hidayaat — malik: "instruction mai sirf
                     instruction ae aur kuch na ae". Maal pehle yahan aata tha;
                     ab uska apna khaana hai. --}}
                <td class="instructions">{{ $line->instructions }}</td>
                {{-- Maal: Party upar, Own neeche. Jis dish par kuch nahi, us
                     ka khaana khali rehta hai — khali jagah bhi ek khabar hai
                     (kuch alag nahi karna). --}}
                <td class="supply">
                    @include('tenant.catering.documents.partials.line-materials', [
                        'materials' => $line->materials_snapshot ?? [],
                        'compact' => true,
                    ])
                </td>
                <td class="done">☐</td>
            </tr>
            @endforeach
        </tbody>
    </table>

{{-- KITCHEN-SHEET-REQUIREMENTS-TOGGLE-1 (26 Sep) — bawarchi is table ko nahi
     parhta, wo sirf jagah leti hai. Ab ye Catering Settings ka switch hai aur
     BAND haalat me aata hai; jise planning ka hisaab chahiye wo khol le.

     Setting se parha ja raha hai, view ko diye gaye kisi variable se nahi: ye
     partial teen jagah se render hoti hai (tanha document, bulk composition,
     aur network print), aur teenon ko alag alag yaad rakhna hi wo tareeqa hai
     jis se ek jagah switch kaam karna chhor deta hai. --}}
@if(!empty($requirements) && \App\Models\Tenant\CateringSetting::tenantDefault()->show_kitchen_requirements)
<div class="req">
    <h3>{{ $t('Consolidated Raw Material Requirements (planning)', 'مجموعی خام مال کی ضروریات') }}</h3>
    <table class="req-table">
        <thead>
            {{-- CAT-PROD-002 — the KITCHEN's number, not the store's.
                 This printed only what our store issues, so a material the
                 customer is bringing appeared as 0 and effectively vanished from
                 the sheet. The kitchen still has to cook with it: the dish needs
                 eight kilos of rice whoever carries it through the door. Both
                 numbers are printed, and where they differ the sheet says why. --}}
            <tr>
                <th>{{ $t('Material', 'خام مال') }}</th>
                <th class="num">{{ $t('Kitchen Needs', 'باورچی خانہ کو درکار') }}</th>
                <th class="num">{{ $t('From Our Store', 'ہمارے اسٹور سے') }}</th>
                <th>{{ $t('Unit', 'یونٹ') }}</th>
                <th>{{ $t('Used By', 'استعمال') }}</th>
            </tr>
        </thead>
        <tbody>
            @foreach($requirements as $req)
            @php
                // Releases frozen before this distinction existed carry only the
                // one figure; for those the two answers really were the same.
                $physical = (float) ($req['physical_qty'] ?? $req['required_qty']);
                $ours = (float) $req['required_qty'];
                $supplied = (float) ($req['customer_supplied_qty'] ?? max($physical - $ours, 0));
                $fmt = fn ($n) => rtrim(rtrim(number_format($n, 3), '0'), '.');
            @endphp
            <tr>
                <td>
                    {{ $req['name'] }}
                    @if($supplied > 0)
                        <div style="font-size:10px; color:#7c2d12;">
                            {{ $t('Customer supplied', 'گاہک فراہم کرے گا') }} — {{ $fmt($supplied) }} {{ $req['unit_code'] }}
                        </div>
                    @endif
                </td>
                <td class="num"><strong>{{ $fmt($physical) }}</strong></td>
                <td class="num">
                    {{ $fmt($ours) }}
                    @if($ours <= 0 && $physical > 0)
                        <div style="font-size:10px; color:#7c2d12;">{{ $t('none', 'کچھ نہیں') }}</div>
                    @endif
                </td>
                <td>{{ $req['unit_code'] }}</td>
                <td>{{ implode(', ', $req['used_by'] ?? []) }}</td>
            </tr>
            @endforeach
        </tbody>
    </table>
</div>
@endif

{{-- KITCHEN-SHEET-A5-1 (doosra daur) — parche ka PAER, purane software ki
     tarah.

     Malik: "address neeche aa raha hai, service time bhi neeche, services
     charges ka service bhi neeche, departure aur us ka time bhi neeche."
     Purane parche par bilkul yehi hai: baayen "SERVICE / 9:00 PM", dayen
     "CANDLE BANQUET JOHAR".

     Ye cheezein pehle SAR me thin aur sar ko itna bhari kar rahi thin ke ek
     safhe par sirf 10 satrein bachti thin. Neeche aa kar wo jagah khane ko
     mil gayi — aur bawarchi ke liye tarteeb bhi durust hui: pehle khana,
     phir "kab aur kahan". --}}
{{-- KITCHEN-SHEET-PREVIEW-TRUTH-1 (29 Sep) — malik: "urdu footer bhi aise
     hi aae, aur time English me jaise English ka aata hai."

     Poore paer par `dir="ltr"`: is se SERVICE/SERVE/DEPARTURE baayen aur
     venue/pata dayen aate hain — bilkul English parche jaisa — chahe
     baqi safha RTL ho. Lafz bhi tarjuma nahi hote (neeche dekho): purane
     software par bhi paer ke ye lafz Latin hain, aur bawarchi-khana unhe
     isi shakl me pehchanta hai. --}}
<div class="foot" dir="ltr">
    <div class="foot-l">
        @if($snapshot['has_service_charge'] ?? false)
            <span class="svc">SERVICE</span>
        @endif
        {{-- KITCHEN-SHEET-ONE-TIME-1 (16 Oct) — malik: "agar departure time ho
             to sirf wo dikhao, serve mat dikhao; departure save na ho to serve
             dikha do — warna serve ki zaroorat nahi."

             Parche par dono chhapte the aur amooman dono ka waqt EK hi hota
             hai, is liye bawarchi-khane ko ek hi cheez do baar nazar aati
             thi. Ab paer par waqt ki sirf EK satar jati hai: departure pehle,
             warna serve.

             Jo cheez is faisle se jaati hai wo likh deni chahiye: jab dono
             waqt alag alag bhare hon, parcha ab sirf ROWANGI ka waqt kehta
             hai aur khana lagne ka waqt chhup jata hai. Malik ne ye poochh
             kar tai kiya. --}}
        @if(!empty($snapshot['dispatch_time']))
            <span class="ft"><span class="ftl">DEPARTURE</span><span class="ftv" dir="ltr">{{ \Carbon\Carbon::parse($snapshot['dispatch_time'])->format('g:i A') }}</span></span>
        @elseif(!empty($snapshot['service_time']))
            <span class="ft"><span class="ftl">SERVE</span><span class="ftv" dir="ltr">{{ \Carbon\Carbon::parse($snapshot['service_time'])->format('g:i A') }}</span></span>
        @endif
    </div>
    {{-- KITCHEN-SHEET-VENUE-ONCE-1 (5 Nov) — client: "2 dafa address aata hai
         kitchen paper mei".

         Paer par venue AUR booking ka pata dono chhapte the, aur operator aksar
         dono khanon me ek hi jagah likhta tha ("johar" / "johar") — prod par 20
         Oct se 31 bookings me dono bhare the, 19 me bilkul ek hi text.

         Owner ka faisla (VENUE-NAME-ONLY-1): venue = hall ka NAAM, poora pata
         Address me — aur parche par DONO, naam phir pata. Pehle socha tha "sirf
         venue"; owner ne naam + pata chuna, kyunke purani bookings ke lambe venue
         asal me pate hain aur nayi bookings me venue chhota naam hoga.

         Is liye qaida "dono, magar koi baat do baar nahi": jo ek doosre me pehle
         se shamil ho (bari/chhoti likhai aur spaces ko chhor kar) — barabar, ya
         ek ka text doosre ke andar — to sirf LAMBA wala chhapta hai. "Universal
         Banquet" + "Universal Banquet (Zaver), 4K chorangi…" → sirf pata;
         "maskan" + "gulshan" → dono. Sirf spaces wala khana khali gina jata hai. --}}
    @php
        $footVenue = trim((string) ($snapshot['venue'] ?? ''));
        $footAddress = trim((string) ($snapshot['customer_address'] ?? ''));
        $footKey = fn (string $s) => mb_strtolower(preg_replace('/\s+/u', ' ', $s) ?? $s);
        if ($footVenue !== '' && $footAddress !== '') {
            $kv = $footKey($footVenue);
            $ka = $footKey($footAddress);
            if (str_contains($ka, $kv)) {
                $footVenue = '';
            } elseif (str_contains($kv, $ka)) {
                $footAddress = '';
            }
        }
        // KITCHEN-SHEET-ADDRESS-CAPS-1 (20 Dec) — owner: "address in kitchen
        // sheet should always be in capital letter", single aur bulk dono.
        // Paer ki jagah wali satar (venue + pata) HAMESHA bare haroof me — chahe
        // operator ne chhoti likhai me likha ho. Sirf chhapai: booking me jo
        // likha hai wahi rehta hai. Dohrao wala qaida upar chhoti likhai par
        // pehle chal chuka, is liye wo nahi badalta. Urdu haroof par mb_strtoupper
        // ka koi asar nahi.
        $footVenue = mb_strtoupper($footVenue, 'UTF-8');
        $footAddress = mb_strtoupper($footAddress, 'UTF-8');
    @endphp
    <div class="foot-r">
        @if($footVenue !== '')
            <div class="venue">{{ $footVenue }}</div>
        @endif
        @if($footAddress !== '')
            <div class="addr">{{ $footAddress }}</div>
        @endif
    </div>
</div>
