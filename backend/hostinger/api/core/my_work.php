<?php
// ─── "What I need to do now" ─────────────────────────────────────
// One list per person: every piece of work that is WAITING for someone who holds a right this person holds.
// Each entry says, in plain words, what is waiting, what to do, and which page to open.
// The same entries, counted for the whole company, draw the map of the order cycle (mail → … → trucks).
// Only counts and words leave this file: never amounts, so a person sees no money they could not already see.

/** step ids of the order cycle, in the order the goods move; 'office' is the work outside the cycle */
const MW_STEPS = ['orders', 'store', 'finance', 'purchasing', 'gate', 'preparation', 'packing', 'trucks', 'office'];

/**
 * [key, step, [[resource, action], …] (any one is enough), SQL that counts (:c = company, :u = me),
 *  title_en, title_ar, do_en, do_ar, page]
 */
function mw_tasks(): array {
    return [
        // 1. orders by e-mail
        ['inbound_new', 'orders', [['inbound-orders', 'approve']],
            "SELECT COUNT(*) FROM inbound_orders WHERE company_id = :c AND status = 'New'",
            'New client orders to review', 'طلبيات عملاء جديدة تنتظر المراجعة',
            'Open each order, check the lines and prices against the client\'s file, then press Confirm or Reject.',
            'افتح كل طلبية، وطابق البنود والأسعار مع ملف العميل، ثم اضغط "تأكيد" أو "رفض".', '/sales/inbound'],
        ['inbound_held', 'orders', [['inbound-orders', 'finance']],
            "SELECT COUNT(*) FROM inbound_orders WHERE company_id = :c AND finance_hold = 1",
            'Orders Finance has stopped', 'طلبيات أوقفتها المالية',
            'Check the reason. When the problem is solved, press Resume so the order moves again.',
            'راجع سبب الإيقاف. عندما تُحل المشكلة اضغط "استئناف" لتتحرك الطلبية من جديد.', '/sales/inbound'],
        // 2. the store checks stock
        ['inbound_store', 'store', [['inbound-orders', 'store']],
            "SELECT COUNT(*) FROM inbound_orders WHERE company_id = :c AND status = 'Confirmed' AND store_status = 'Waiting' AND finance_hold = 0",
            'Confirmed orders: check what is in stock', 'طلبيات مؤكدة: افحص الموجود في المخزن',
            'For each order the system shows what is in stock. If something is short, send the list to Purchasing (you may add extra for stock).',
            'لكل طلبية يعرض النظام الموجود في المخزن. إذا نقص شيء أرسل قائمة الشراء للمشتريات (ويمكنك إضافة كمية زائدة للمخزون).', '/sales/inbound'],
        ['returns_store', 'store', [['supplier-returns', 'store']],
            "SELECT COUNT(*) FROM supplier_returns WHERE company_id = :c AND status = 'Pending_store'",
            'Returns to sellers waiting for your approval', 'مرتجعات للبائعين تنتظر موافقتك',
            'Check the weight and the reason, then approve so the goods can go back to the seller.',
            'راجع الوزن والسبب، ثم وافق حتى ترجع البضاعة للبائع.', '/inventory/returns'],
        ['returns_out', 'store', [['supplier-returns', 'store']],
            "SELECT COUNT(*) FROM supplier_returns WHERE company_id = :c AND status = 'Pending'",
            'Returns waiting to leave on a truck', 'مرتجعات تنتظر أن تخرج على شاحنة',
            'When the seller\'s truck takes the goods, write the plate and driver and press Returned.',
            'عندما تأخذ شاحنة البائع البضاعة، اكتب رقم اللوحة واسم السائق واضغط "تم الإرجاع".', '/inventory/returns'],
        ['prep_results', 'store', [['prep-orders', 'store']],
            "SELECT COUNT(*) FROM prep_orders WHERE company_id = :c AND status = 'Awaiting_Inspection' AND store_accepted_by IS NULL",
            'Preparation results to receive back into the store', 'نتائج تجهيز ترجع للمخزن وتنتظر استلامك',
            'Weigh what preparation sends back (each grade) and accept it if the weights match.',
            'زن ما رجع من التجهيز (كل درجة على حدة)، واقبله إذا كانت الأوزان مطابقة.', '/production/queue'],
        ['entry_store', 'store', [['entry-permits', 'store']],
            "SELECT COUNT(*) FROM entry_permits WHERE company_id = :c AND status = 'Requested'",
            'Trucks asking to enter: is there room?', 'شاحنات تطلب الدخول: هل يوجد مكان؟',
            'Check there is room in the cold rooms, then approve or refuse the entry.',
            'تأكد من وجود مكان في غرف التبريد، ثم وافق على الدخول أو ارفضه.', '/procurement/entry-permits'],
        // 3. finance
        ['lists_finance', 'finance', [['sourcing', 'finance']],
            "SELECT COUNT(*) FROM sourcing_lists WHERE company_id = :c AND status = 'Open' AND finance_status = 'Pending'",
            'Purchase lists waiting for Finance', 'قوائم شراء تنتظر اعتماد المالية',
            'Approve the amount and choose how the seller is paid (now / monthly / other), or reject with a reason.',
            'اعتمد المبلغ واختر طريقة الدفع للبائع (فوراً / شهري / أخرى)، أو ارفض مع كتابة السبب.', '/procurement/sourcing'],
        ['lists_proof', 'finance', [['sourcing', 'finance']],
            "SELECT COUNT(*) FROM sourcing_lists WHERE company_id = :c AND status = 'Open' AND finance_status = 'Approved' AND proof_required = 1 AND proof_attachment_id IS NULL",
            'Approved lists waiting for the transfer photo', 'قوائم معتمدة تنتظر صورة التحويل',
            'Upload the photo of the bank transfer. The buyers cannot start until it is uploaded.',
            'ارفع صورة التحويل البنكي. لا يبدأ المندوبون الشراء حتى تُرفع.', '/procurement/sourcing'],
        ['gate_finance', 'finance', [['deliveries', 'finance']],
            "SELECT COUNT(*) FROM deliveries WHERE company_id = :c AND status IN ('Arrived','Checking','Ready') AND finance_status IS NULL",
            'Trucks at the gate waiting for the Finance check', 'شاحنات عند البوابة تنتظر فحص المالية',
            'Compare the delivery note with the goods on the truck and mark the papers and the goods as correct or not.',
            'طابق إذن التسليم مع البضاعة على الشاحنة، وحدد هل الأوراق والبضاعة صحيحة.', '/inventory/receiving'],
        ['ap_invoices', 'finance', [['ap-invoices', 'approve']],
            "SELECT COUNT(*) FROM ap_invoices WHERE company_id = :c AND status = 'Pending'",
            'Supplier invoices waiting for approval', 'فواتير موردين تنتظر الاعتماد',
            'Check each invoice against what was received, then approve, hold or reject it.',
            'طابق كل فاتورة مع ما تم استلامه، ثم اعتمدها أو أوقفها أو ارفضها.', '/accounting/invoices'],
        ['ap_payments', 'finance', [['ap-payments', 'approve']],
            "SELECT COUNT(*) FROM ap_payments WHERE company_id = :c AND status = 'Pending'",
            'Payments to suppliers waiting for approval', 'دفعات للموردين تنتظر الاعتماد',
            'Check the amount and the supplier, then approve the payment.',
            'راجع المبلغ والمورد، ثم اعتمد الدفعة.', '/accounting/payments'],
        ['market_cash', 'finance', [['market-purchases', 'approve']],
            "SELECT COUNT(*) FROM market_purchases WHERE company_id = :c AND status IN ('Submitted','Settlement_Submitted')",
            'Market purchases waiting for approval or settlement', 'مشتريات سوق تنتظر الاعتماد أو التسوية',
            'Approve the buyer\'s request, or check the receipts the buyer brought back and settle.',
            'اعتمد طلب المندوب، أو راجع الإيصالات التي رجع بها المندوب وقم بالتسوية.', '/procurement/market'],
        // 4. purchasing
        ['lines_assign', 'purchasing', [['sourcing', 'approve']],
            "SELECT COUNT(*) FROM sourcing_lines l JOIN sourcing_lists s ON s.id = l.list_id WHERE s.company_id = :c AND s.status = 'Open' AND s.finance_status = 'Approved' AND l.buyer_id IS NULL",
            'Items to give to a buyer', 'أصناف تحتاج توزيعاً على المندوبين',
            'Choose a buyer for each item. The buyer then sees it in "My buying".',
            'اختر مندوباً لكل صنف، فيظهر عنده في "مشترياتي".', '/procurement/sourcing'],
        ['buys_extra', 'purchasing', [['sourcing', 'approve']],
            "SELECT COUNT(*) FROM sourcing_buys WHERE company_id = :c AND status = 'Pending'",
            'Buyers bought more than asked: decide', 'مندوبون اشتروا أكثر من المطلوب: قرر',
            'Keep the extra for stock, or keep only what the list asked for.',
            'اقبل الزيادة للمخزون، أو اقبل الكمية المطلوبة فقط.', '/procurement/sourcing'],
        ['my_buying', 'purchasing', [['sourcing', 'buy']],
            "SELECT COUNT(*) FROM sourcing_lines l JOIN sourcing_lists s ON s.id = l.list_id WHERE s.company_id = :c AND s.status = 'Open' AND l.buyer_id = :u
               AND l.need_kg > (SELECT COALESCE(SUM(GREATEST(0, x.kg_for_order - x.returned_kg)), 0) FROM sourcing_buys x WHERE x.line_id = l.id AND x.status <> 'Rejected') + 0.0005",
            'Items you have to buy', 'أصناف مطلوب منك شراؤها',
            'Buy from the market, then record the seller, the weight and the price of what you bought.',
            'اشترِ من السوق، ثم سجّل البائع والوزن والسعر لما اشتريته.', '/procurement/my-buying'],
        ['price_week', 'purchasing', [['price-weeks', 'approve']],
            "SELECT COUNT(*) FROM price_weeks WHERE company_id = :c AND status = 'Open'",
            'The weekly price meeting is open', 'اجتماع الأسعار الأسبوعي مفتوح',
            'Agree this week\'s prices and press Decide.',
            'اتفقوا على أسعار هذا الأسبوع، ثم اضغط "اعتماد".', '/procurement/pricing'],
        ['pr_approve', 'purchasing', [['purchase-requests', 'approve']],
            "SELECT COUNT(*) FROM purchase_requests WHERE company_id = :c AND status = 'Pending'",
            'Purchase requests waiting for approval', 'طلبات شراء تنتظر الاعتماد',
            'Read each request and approve or reject it.',
            'اقرأ كل طلب، ثم اعتمده أو ارفضه.', '/procurement/requests'],
        ['po_approve', 'purchasing', [['purchase-orders', 'approve']],
            "SELECT COUNT(*) FROM purchase_orders WHERE company_id = :c AND status = 'Submitted'",
            'Purchase orders waiting for approval', 'أوامر شراء تنتظر الاعتماد',
            'Check the supplier, quantities and prices, then approve.',
            'راجع المورد والكميات والأسعار، ثم اعتمد.', '/procurement/purchase-orders'],
        // 5. the gate
        ['entry_gate', 'gate', [['entry-permits', 'gate']],
            "SELECT COUNT(*) FROM entry_permits WHERE company_id = :c AND status IN ('Store_Approved','Issued')",
            'Trucks allowed in: issue the permit / let them enter', 'شاحنات مسموح لها بالدخول: أصدر التصريح أو سجّل الدخول',
            'Check the plate and driver against the permit, then record that the truck entered.',
            'طابق رقم اللوحة والسائق مع التصريح، ثم سجّل دخول الشاحنة.', '/procurement/entry-permits'],
        ['gate_weigh', 'gate', [['deliveries', 'create']],
            "SELECT COUNT(*) FROM deliveries WHERE company_id = :c AND status = 'Arrived'",
            'Trucks that arrived: weigh and take the temperature', 'شاحنات وصلت: زِن وقِس الحرارة',
            'Write the full weight of the truck and the temperature of the air and of the goods.',
            'اكتب وزن الشاحنة المحمّلة، وحرارة الهواء وحرارة البضاعة.', '/inventory/receiving'],
        ['gate_temp', 'gate', [['deliveries', 'approve']],
            "SELECT COUNT(*) FROM deliveries WHERE company_id = :c AND status = 'Temp_Hold'",
            'Trucks too warm: accept or refuse', 'شاحنات حرارتها أعلى من المسموح: اقبل أو ارفض',
            'Decide whether the goods can still be accepted, and write why.',
            'قرر هل يمكن قبول البضاعة رغم الحرارة، واكتب السبب.', '/inventory/receiving'],
        ['gate_count', 'gate', [['deliveries', 'count']],
            "SELECT COUNT(*) FROM deliveries WHERE company_id = :c AND status IN ('Arrived','Checking','Ready') AND counted_by IS NULL",
            'Trucks waiting to be counted', 'شاحنات تنتظر العدّ',
            'Count the boxes or bags on the truck and write the number.',
            'عُدّ الصناديق أو الأكياس على الشاحنة واكتب العدد.', '/inventory/receiving'],
        ['gate_quality', 'gate', [['deliveries', 'store'], ['quality-holds', 'create']],
            "SELECT COUNT(*) FROM deliveries WHERE company_id = :c AND status = 'Checking'",
            'Trucks waiting for the quality check', 'شاحنات تنتظر فحص الجودة',
            'Look at the goods and record good or bad. If bad, write what is wrong.',
            'افحص البضاعة وسجّل "جيدة" أو "سيئة". إذا كانت سيئة اكتب ما المشكلة.', '/inventory/receiving'],
        ['gate_deal', 'gate', [['deliveries', 'deal']],
            "SELECT COUNT(*) FROM deliveries WHERE company_id = :c AND status NOT IN ('Stored','Rejected') AND store_quality = 'bad' AND return_deal IS NULL",
            'Bad goods at the gate: choose the deal with the seller', 'بضاعة سيئة عند البوابة: اختر الاتفاق مع البائع',
            'Choose: return everything, return within a day, or keep the good part and return the bad.',
            'اختر: إرجاع الكل، أو إرجاع خلال يوم، أو أخذ الجيد وإرجاع السيئ.', '/inventory/receiving'],
        ['gate_sort', 'gate', [['deliveries', 'sort']],
            "SELECT COUNT(*) FROM deliveries WHERE company_id = :c AND gate_sort_status = 'Waiting'",
            'Trucks to sort at the gate (good from bad)', 'شاحنات تحتاج فرز الجيد من السيئ عند البوابة',
            'Separate the good from the bad and write the weight of each.',
            'افصل الجيد عن السيئ واكتب وزن كل منهما.', '/inventory/receiving'],
        ['gate_sort_ok', 'gate', [['deliveries', 'store']],
            "SELECT COUNT(*) FROM deliveries WHERE company_id = :c AND gate_sort_status = 'Sorted'",
            'Gate sorting waiting for the store\'s approval', 'فرز البوابة ينتظر موافقة المخزن',
            'Check the good and bad weights, then approve or send back to be sorted again.',
            'راجع وزن الجيد والسيئ، ثم وافق أو أعِد الفرز.', '/inventory/receiving'],
        ['gate_putaway', 'gate', [['stock', 'create']],
            "SELECT COUNT(*) FROM deliveries WHERE company_id = :c AND status = 'Ready'",
            'Accepted trucks: put the goods into the store', 'شاحنات مقبولة: أدخل البضاعة للمخزن',
            'Choose the cold room for each item and confirm the put-away.',
            'اختر غرفة التبريد لكل صنف، ثم أكّد الإدخال.', '/inventory/receiving'],
        // 6. preparation and sorting
        ['prep_waiting', 'preparation', [['prep-orders', 'create']],
            "SELECT COUNT(*) FROM client_orders o WHERE o.company_id = :c AND o.status IN ('Draft','Reserved','Short') AND NOT EXISTS (SELECT 1 FROM prep_orders p WHERE p.client_order_id = o.id AND p.status <> 'Cancelled')",
            'Client orders waiting for preparation', 'طلبيات عملاء تنتظر التجهيز',
            'Open the order, ask the store for the goods, and start a preparation order.',
            'افتح الطلبية، واطلب البضاعة من المخزن، وابدأ أمر تجهيز.', '/production/queue'],
        ['prep_running', 'preparation', [['prep-orders', 'edit']],
            "SELECT COUNT(*) FROM prep_orders WHERE company_id = :c AND status IN ('Approved','In_Progress')",
            'Preparation orders in progress: enter the results', 'أوامر تجهيز جارية: سجّل النتائج',
            'When the work is done, write the weight of each grade (High, M, Low, EX).',
            'عند انتهاء العمل، اكتب وزن كل درجة (High، M، Low، EX).', '/production'],
        ['prep_approve', 'preparation', [['prep-orders', 'approve']],
            "SELECT COUNT(*) FROM prep_orders WHERE company_id = :c AND (status = 'Draft' OR (status = 'Awaiting_Inspection' AND store_accepted_by IS NOT NULL))",
            'Preparation orders to approve or sign off', 'أوامر تجهيز تنتظر الاعتماد أو الإقفال',
            'Approve new orders so work can start; sign off finished ones the store has received.',
            'اعتمد الأوامر الجديدة ليبدأ العمل، وأقفل الأوامر المنتهية التي استلمها المخزن.', '/production'],
        ['sorting_runs', 'preparation', [['sorting-runs', 'create'], ['sorting-runs', 'edit']],
            "SELECT COUNT(*) FROM sorting_runs WHERE company_id = :c AND status = 'In_Progress'",
            'Sorting in progress: enter the weights', 'فرز جارٍ: سجّل الأوزان',
            'Write the weight of each grade the sorting produced.',
            'اكتب وزن كل درجة خرجت من الفرز.', '/inventory/sorting'],
        ['sorting_sign', 'preparation', [['sorting-runs', 'signoff']],
            "SELECT COUNT(*) FROM sorting_runs WHERE company_id = :c AND status = 'Awaiting_Signoff'",
            'Sorting waiting for the quality sign-off', 'فرز ينتظر توقيع الجودة',
            'Check the grades and sign off.',
            'راجع الدرجات ثم وقّع.', '/inventory/sorting'],
        // 7. packing
        ['pack_decide', 'packing', [['pack-orders', 'decide']],
            "SELECT COUNT(*) FROM pack_orders WHERE company_id = :c AND status = 'Draft'",
            'Packing orders: choose the box', 'أوامر تعبئة: اختر نوع العبوة',
            'Choose the box size and how many boxes go in a carton, as the client\'s contract says.',
            'اختر حجم العبوة وعدد العبوات في الكرتونة حسب عقد العميل.', '/production/packing'],
        ['pack_work', 'packing', [['pack-orders', 'edit']],
            "SELECT COUNT(*) FROM pack_orders WHERE company_id = :c AND status IN ('Ready','In_Progress')",
            'Packing to do', 'تعبئة مطلوبة',
            'Start the packing, then write how many boxes, cartons and pallets were packed.',
            'ابدأ التعبئة، ثم اكتب عدد العبوات والكراتين والطبليات.', '/production/packing'],
        // 8. trucks to the client
        ['ship_load', 'trucks', [['shipments', 'load']],
            "SELECT COUNT(*) FROM shipments WHERE company_id = :c AND status = 'Draft'",
            'Shipments to load on a truck', 'شحنات تنتظر التحميل على شاحنة',
            'Choose the truck and driver and record what was loaded.',
            'اختر الشاحنة والسائق، وسجّل ما تم تحميله.', '/sales/shipments'],
        ['ship_invoice', 'trucks', [['shipments', 'invoice']],
            "SELECT COUNT(*) FROM shipments WHERE company_id = :c AND status = 'Loaded' AND invoice_id IS NULL",
            'Loaded trucks waiting for the invoice', 'شاحنات محمّلة تنتظر الفاتورة',
            'Issue the client\'s invoice for what is on the truck.',
            'أصدر فاتورة العميل لما هو على الشاحنة.', '/sales/shipments'],
        ['ship_gate', 'trucks', [['shipments', 'gate']],
            "SELECT COUNT(*) FROM shipments WHERE company_id = :c AND (status = 'Permit_Issued' OR (status = 'Loaded' AND invoice_id IS NOT NULL))",
            'Trucks ready to leave', 'شاحنات جاهزة للخروج',
            'Issue the exit permit, check the truck, and record that it left.',
            'أصدر تصريح الخروج، وافحص الشاحنة، وسجّل خروجها.', '/sales/shipments'],
        // the office
        ['leave_decide', 'office', [['hr-leaves', 'manage']],
            "SELECT COUNT(*) FROM leave_requests WHERE company_id = :c AND status = 'Pending'",
            'Leave requests waiting for a decision', 'طلبات إجازة تنتظر القرار',
            'Approve or reject each request.',
            'وافق على كل طلب أو ارفضه.', '/hr/leave'],
        ['it_new', 'office', [['it-tickets', 'manage']],
            "SELECT COUNT(*) FROM it_tickets WHERE company_id = :c AND status = 'New'",
            'New IT tickets to assign', 'بلاغات تقنية جديدة تحتاج توزيعاً',
            'Give each ticket to a member of IT support.',
            'أعطِ كل بلاغ لأحد أفراد الدعم التقني.', '/it'],
        ['it_mine', 'office', [['it-tickets', 'work']],
            "SELECT COUNT(*) FROM it_tickets WHERE company_id = :c AND assignee_id = :u AND status IN ('Assigned','In_Progress','Waiting')",
            'IT tickets assigned to you', 'بلاغات تقنية مسندة إليك',
            'Solve the problem and mark the ticket resolved.',
            'حل المشكلة ثم علّم البلاغ "تم الحل".', '/it'],
    ];
}

/** may this person do the work behind this task? (the same rule the server applies to the action) */
function mw_allowed(array $u, array $perms): bool {
    foreach ($perms as [$r, $a]) {
        if (isset(RESOURCE_MODULE[$r]) && !module_enabled((int)$u['company_id'], RESOURCE_MODULE[$r])) continue;
        if (permission_allows($u['permissions'], $r, $a)) return true;
    }
    return false;
}

function mw_count(string $sql, int $cid, int $uid): int {
    $q = db()->prepare($sql);
    $p = ['c' => $cid];
    if (str_contains($sql, ':u')) $p['u'] = $uid;
    $q->execute($p);
    return (int)$q->fetchColumn();
}

/** my waiting work, plus (for managers) the whole cycle */
function mw_list(array $u): array {
    $cid = (int)$u['company_id']; $uid = (int)$u['user_id'];
    $seeAll = permission_allows($u['permissions'], 'dashboard', 'view');
    $mine = []; $steps = array_fill_keys(MW_STEPS, 0);
    foreach (mw_tasks() as [$key, $step, $perms, $sql, $ten, $tar, $den, $dar, $page]) {
        $mineToo = mw_allowed($u, $perms);
        if (!$mineToo && !$seeAll) continue;
        if (!$mineToo && str_contains($sql, ':u')) continue;   // "assigned to me" means nothing to an onlooker
        $n = mw_count($sql, $cid, $uid);
        if ($seeAll && $key !== 'inbound_held') $steps[$step] += $n;
        if ($mineToo && $n > 0) $mine[] = ['key' => $key, 'step' => $step, 'count' => $n, 'title_en' => $ten, 'title_ar' => $tar, 'do_en' => $den, 'do_ar' => $dar, 'page' => $page];
    }
    $out = ['tasks' => $mine, 'total' => array_sum(array_column($mine, 'count'))];
    if ($seeAll) $out['cycle'] = array_map(fn($s) => ['step' => $s, 'waiting' => $steps[$s]], array_values(array_diff(MW_STEPS, ['office'])));
    return $out;
}
