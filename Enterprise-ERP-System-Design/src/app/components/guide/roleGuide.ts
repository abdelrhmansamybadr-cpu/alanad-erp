/**
 * Every role explained in plain words: who you are in the system, what your day looks like, and where you start.
 * Shown on the home page so a new employee understands their job in the system without asking anybody.
 * Keys are roles.role_key (me.role). A role that is not listed (a custom role) gets FALLBACK.
 */
export interface RoleGuide { en: string; ar: string; steps_en: string[]; steps_ar: string[] }

const FALLBACK: RoleGuide = {
  en: "You see the pages your company gave your role. Start with \"What I need to do now\" below.",
  ar: "تظهر لك الصفحات التي أعطتها الشركة لدورك. ابدأ من قائمة \"المطلوب مني الآن\" في الأسفل.",
  steps_en: ["Open the first task in the list.", "Each page has a short explanation at the top: read it once.", "When the list is empty, nothing is waiting for you."],
  steps_ar: ["افتح أول مهمة في القائمة.", "في أعلى كل صفحة شرح قصير، اقرأه مرة واحدة.", "عندما تصبح القائمة فارغة فلا شيء ينتظرك."],
};

export const ROLE_GUIDE: Record<string, RoleGuide> = {
  admin: {
    en: "You run the system: users, roles, settings, and you can see every step of the order cycle.",
    ar: "أنت مسؤول النظام: المستخدمون، والصلاحيات، والإعدادات، وترى كل خطوة في دورة الطلبية.",
    steps_en: ["Look at the order cycle map below: a red number is a step where work is waiting.", "Add employees from Admin → Users and give each one a role.", "If someone is stuck, open their step from the map."],
    steps_ar: ["انظر إلى خريطة الدورة في الأسفل: الرقم الأحمر يعني خطوة فيها عمل ينتظر.", "أضف الموظفين من لوحة الإدارة ← المستخدمون، وأعطِ كل واحد دوره.", "إذا توقف شيء عند أحد، افتح خطوته من الخريطة."],
  },
  manager: {
    en: "You approve: purchase requests, orders, invoices and payments wait for your decision.",
    ar: "أنت المعتمِد: طلبات الشراء والأوامر والفواتير والدفعات تنتظر قرارك.",
    steps_en: ["Open each item in \"What I need to do now\".", "Approve, or reject and write the reason.", "Watch the order cycle map for steps that are piling up."],
    steps_ar: ["افتح كل بند في \"المطلوب مني الآن\".", "اعتمد، أو ارفض واكتب السبب.", "راقب خريطة الدورة لترى أين تتكدس الطلبيات."],
  },
  user: {
    en: "You use your own services: leave, IT problems and your profile.",
    ar: "تستخدم خدماتك الشخصية: الإجازات، وبلاغات الأعطال، وبياناتك.",
    steps_en: ["To ask for leave: My leave → New request.", "If your computer or printer has a problem: My IT tickets → New ticket.", "Your documents and their expiry dates are in My profile."],
    steps_ar: ["لطلب إجازة: إجازاتي ← طلب جديد.", "إذا تعطل جهازك أو الطابعة: بلاغاتي التقنية ← بلاغ جديد.", "وثائقك وتواريخ انتهائها في بياناتي."],
  },
  viewer: {
    en: "You can look at everything but change nothing.",
    ar: "تستطيع مشاهدة كل شيء، لكن لا تستطيع تعديل أي شيء.",
    steps_en: ["Use the menu on the side to open any section.", "The order cycle map shows where orders are now."],
    steps_ar: ["استخدم القائمة الجانبية لفتح أي قسم.", "خريطة الدورة تبين أين وصلت الطلبيات الآن."],
  },
  order_reviewer: {
    en: "Client orders arrive by e-mail. You check each one and confirm it so the store can start.",
    ar: "طلبيات العملاء تصل بالبريد. أنت تراجع كل طلبية وتؤكدها ليبدأ المخزن.",
    steps_en: ["Open \"New client orders to review\".", "Compare the lines with the client's PDF shown next to them; correct any line the system read wrong.", "Press Confirm (or Reject with a reason)."],
    steps_ar: ["افتح \"طلبيات عملاء جديدة تنتظر المراجعة\".", "قارن البنود مع ملف PDF الظاهر بجانبها، وصحح أي بند قرأه النظام خطأ.", "اضغط \"تأكيد\" (أو \"رفض\" مع كتابة السبب)."],
  },
  store_head: {
    en: "Every confirmed order comes to you first. You say what is in stock and ask Purchasing for what is short. Everything enters and leaves through you.",
    ar: "كل طلبية مؤكدة تصل إليك أولاً. تحدد الموجود في المخزن وتطلب الناقص من المشتريات. كل شيء يدخل ويخرج عن طريقك.",
    steps_en: ["Check confirmed orders: send what is short to Purchasing.", "Approve the sorting done at the gate and the returns to sellers.", "Receive back what preparation produced, and check the weights."],
    steps_ar: ["افحص الطلبيات المؤكدة وأرسل الناقص للمشتريات.", "وافق على فرز البوابة وعلى المرتجعات للبائعين.", "استلم ما رجع من التجهيز وراجع الأوزان."],
  },
  storekeeper: {
    en: "You keep the cold rooms: what comes in from the gate, what goes to preparation, and what goes out on trucks.",
    ar: "أنت أمين غرف التبريد: ما يدخل من البوابة، وما يذهب للتجهيز، وما يخرج على الشاحنات.",
    steps_en: ["At the gate: say if the quality looks good or bad.", "Put accepted goods into a cold room.", "Use the oldest goods first (the \"Use first\" page)."],
    steps_ar: ["عند البوابة: حدد هل الجودة جيدة أو سيئة.", "أدخل البضاعة المقبولة إلى غرفة تبريد.", "استخدم الأقدم أولاً (صفحة \"استخدم أولاً\")."],
  },
  purchasing_head: {
    en: "You receive the store's purchase lists (after Finance approves them) and give each item to a buyer.",
    ar: "تستلم قوائم الشراء من المخزن (بعد اعتماد المالية) وتوزع كل صنف على مندوب.",
    steps_en: ["Give each item of a new list to a buyer.", "If a buyer bought more than asked, decide whether to keep the extra.", "Run the weekly price meeting."],
    steps_ar: ["وزّع كل صنف في القائمة الجديدة على مندوب.", "إذا اشترى مندوب أكثر من المطلوب، قرر هل تُقبل الزيادة.", "أدِر اجتماع الأسعار الأسبوعي."],
  },
  buyer: {
    en: "You buy from the market the items Purchasing gave you.",
    ar: "تشتري من السوق الأصناف التي أعطتك إياها المشتريات.",
    steps_en: ["Open My buying: it lists what you must buy and the highest price allowed.", "After buying, record the seller, the weight and the price.", "The truck then goes to the gate."],
    steps_ar: ["افتح \"مشترياتي\": فيها ما يجب أن تشتريه وأعلى سعر مسموح.", "بعد الشراء سجّل البائع والوزن والسعر.", "بعدها تذهب الشاحنة إلى البوابة."],
  },
  sales_accountant: {
    en: "You are Finance: you approve purchase lists and payment terms, check trucks at the gate, issue client invoices and collect money.",
    ar: "أنت المالية: تعتمد قوائم الشراء وطريقة الدفع، وتفحص الشاحنات عند البوابة، وتصدر فواتير العملاء وتحصّل المال.",
    steps_en: ["Approve or reject purchase lists, and upload the transfer photo when needed.", "Stop an order with a reason if the client must not be served.", "Issue the invoice for each loaded truck and record receipts."],
    steps_ar: ["اعتمد قوائم الشراء أو ارفضها، وارفع صورة التحويل عند الحاجة.", "أوقف أي طلبية مع ذكر السبب إذا كان يجب ألا يُخدم العميل.", "أصدر فاتورة كل شاحنة محمّلة وسجّل التحصيلات."],
  },
  receiving_finance: {
    en: "At the gate you check the papers against the goods on each truck.",
    ar: "عند البوابة تطابق الأوراق مع البضاعة على كل شاحنة.",
    steps_en: ["Open each waiting truck.", "Compare the delivery note with what is on the truck.", "Mark papers and goods as correct or not."],
    steps_ar: ["افتح كل شاحنة منتظرة.", "قارن إذن التسليم مع ما على الشاحنة.", "حدد هل الأوراق والبضاعة صحيحة."],
  },
  gate_officer: {
    en: "You control the gate: trucks in (with a permit) and trucks out (with an exit permit).",
    ar: "أنت مسؤول البوابة: دخول الشاحنات (بتصريح) وخروجها (بتصريح خروج).",
    steps_en: ["Check the plate and driver of each arriving truck and let it in.", "Weigh it and take the temperature.", "Let loaded trucks leave once they have their invoice and exit permit."],
    steps_ar: ["طابق رقم اللوحة والسائق لكل شاحنة واصلة واسمح لها بالدخول.", "زِنها وقِس الحرارة.", "اسمح للشاحنات المحمّلة بالخروج بعد وجود الفاتورة وتصريح الخروج."],
  },
  counter: {
    en: "You count the boxes or bags on every truck that arrives.",
    ar: "تعدّ الصناديق أو الأكياس على كل شاحنة تصل.",
    steps_en: ["Open each truck waiting to be counted.", "Count and write the number.", "If it differs from the delivery note, the system warns Finance."],
    steps_ar: ["افتح كل شاحنة تنتظر العدّ.", "عُدّ واكتب العدد.", "إذا اختلف عن إذن التسليم ينبه النظام المالية."],
  },
  quality_inspector: {
    en: "You decide whether goods are good enough: at the gate and after sorting.",
    ar: "تقرر هل البضاعة جيدة: عند البوابة وبعد الفرز.",
    steps_en: ["Check each truck waiting for quality and record good or bad.", "Sign off finished sorting.", "Put goods on hold if something is wrong."],
    steps_ar: ["افحص كل شاحنة تنتظر الجودة وسجّل جيدة أو سيئة.", "وقّع على الفرز المنتهي.", "أوقف البضاعة (حجز) إذا وجدت مشكلة."],
  },
  qc_officer: {
    en: "You check quality at every step and record food-safety checks.",
    ar: "تفحص الجودة في كل خطوة وتسجل فحوصات سلامة الغذاء.",
    steps_en: ["Open your waiting checks.", "Record the result and any problem."],
    steps_ar: ["افتح الفحوصات التي تنتظرك.", "سجّل النتيجة وأي مشكلة."],
  },
  sorter: {
    en: "You sort goods into grades: High, M (second), Low and EX (to destroy).",
    ar: "تفرز البضاعة إلى درجات: High، وM (ثانية)، وLow، وEX (للإتلاف).",
    steps_en: ["Open the sorting in progress.", "Write the weight of each grade.", "Send it for the quality sign-off."],
    steps_ar: ["افتح الفرز الجاري.", "اكتب وزن كل درجة.", "أرسله لتوقيع الجودة."],
  },
  head_of_preparation: {
    en: "You prepare client orders: take goods from the store, sort them into grades, then pack per the client's contract. Everything goes back to the store after each step.",
    ar: "تجهز طلبيات العملاء: تأخذ البضاعة من المخزن، وتفرزها إلى درجات، ثم تعبئها حسب عقد العميل. بعد كل خطوة ترجع البضاعة للمخزن.",
    steps_en: ["Open \"Client orders waiting for preparation\" and start a preparation order.", "Enter the weight of each grade when done.", "If a lot is too bad, reject it: it goes back to the seller."],
    steps_ar: ["افتح \"طلبيات عملاء تنتظر التجهيز\" وابدأ أمر تجهيز.", "سجّل وزن كل درجة عند الانتهاء.", "إذا كانت الدفعة سيئة جداً ارفضها، فترجع للبائع."],
  },
  packer: {
    en: "You pack the goods in the boxes the client's contract asks for.",
    ar: "تعبئ البضاعة في العبوات التي يطلبها عقد العميل.",
    steps_en: ["Open the packing to do.", "Start, pack, then write boxes, cartons and pallets."],
    steps_ar: ["افتح التعبئة المطلوبة.", "ابدأ، وعبّئ، ثم اكتب عدد العبوات والكراتين والطبليات."],
  },
  dispatcher: {
    en: "You load the trucks that take the goods to clients.",
    ar: "تحمّل الشاحنات التي تأخذ البضاعة للعملاء.",
    steps_en: ["Open shipments waiting to load.", "Choose the truck and driver, scan or tick what goes on it."],
    steps_ar: ["افتح الشحنات المنتظرة للتحميل.", "اختر الشاحنة والسائق، وحدد ما يُحمّل عليها."],
  },
  hr_officer: {
    en: "You keep employee records, leave and document expiry dates.",
    ar: "تدير بيانات الموظفين والإجازات وتواريخ انتهاء الوثائق.",
    steps_en: ["Decide waiting leave requests.", "Renew documents shown in red on the expiry page.", "Link each new employee to their user account."],
    steps_ar: ["قرر في طلبات الإجازة المنتظرة.", "جدد الوثائق الظاهرة بالأحمر في صفحة الانتهاء.", "اربط كل موظف جديد بحساب المستخدم الخاص به."],
  },
  it_staff: {
    en: "You solve the IT problems assigned to you.",
    ar: "تحل الأعطال التقنية المسندة إليك.",
    steps_en: ["Open the tickets assigned to you.", "Solve the problem and mark it resolved."],
    steps_ar: ["افتح البلاغات المسندة إليك.", "حل المشكلة وعلّمها \"تم الحل\"."],
  },
  it_manager: {
    en: "You receive every IT ticket and give it to someone in IT support.",
    ar: "تستلم كل بلاغ تقني وتسنده لأحد أفراد الدعم.",
    steps_en: ["Assign new tickets.", "Follow late tickets."],
    steps_ar: ["وزّع البلاغات الجديدة.", "تابع البلاغات المتأخرة."],
  },
};

export const roleGuide = (role: string | undefined | null): RoleGuide => (role && ROLE_GUIDE[role]) || FALLBACK;
