# Slax: a short guide for the family

[English](#english) · [עברית](#hebrew) · [Français](#francais)

> Note for the maintainer: the Hebrew part is a draft written without a native speaker. Review
> it (wording, and the button names against the app in Hebrew) before you share this guide.
> The same goes for the Hebrew strings added with the Accounts tab in
> `frontend/src/i18n/he.json`: `admin.tab.accounts`, every `admin.accounts.*` key (title,
> hint, member, demo, admin, banned, seen, never, none, makeMember, makeDemo, memberTitle,
> memberBody, demoTitle, demoBody, madeMember, madeDemo), `admin.error.cannot_change_admin`,
> `admin.error.cannot_change_seed`, `admin.action.user.made_member` and
> `admin.action.user.made_demo`.
> Likewise the task lists: every `tasks.*` key and `nav.tasks` in `he.json`, the Hebrew lines
> of `backend/lang/he/push.php` (`title_task`, `body_task`) and `backend/lang/he/tasks.php`,
> and part 7 below in Hebrew. Also part 8 (General Claude) in Hebrew.

<a id="english"></a>

## English

**This is a test.** Slax is a chat for the family that we are trying out together. Some
things may not work yet; when something goes wrong, tell us (part 6): that is how it gets
fixed.

### 1. Open Slax and sign in

1. Open **https://slax.yechpa.com** (or the address you were sent).
2. Tap **Continue with Google** and pick your Google account. Slax has no password of its own.
3. The first time, tell the person who invited you that you have signed in. They mark your
   account as family ("member"). **Wait for their OK before you write**: until then, what you
   write can be erased during the night.

### 2. Install it (once on each device)

- **iPhone or iPad**: open the address in **Safari**. Tap the Share button (a square with an
  arrow; on some versions it is under the ••• button), then **Add to Home Screen**, then
  **Add**. From now on, open Slax **from its icon** on the Home Screen, not from Safari. The
  icon asks you to sign in once more: that is normal.
- **Android**: open the address in **Chrome**. Open the menu of channels (☰, at the top), tap
  your name at the bottom, then **Install Slax**. If it is not there: Chrome's ⋮ menu, then
  **Install app** (or **Add to Home screen**).
- **Computer**: in **Chrome** or **Edge**, click the install icon at the right end of the
  address bar (a small screen with an arrow), then **Install**.

### 3. Turn on notifications (on each device)

1. Tap your name at the bottom of the channel menu (the account menu).
2. Turn on **Notifications on this device**, and answer **Allow**.
3. Tap **Send a test**: a notification should appear within a few seconds.

On an **iPhone**, this works only in the installed app (opened from its icon) and only with
iOS 16.4 or later (Settings → General → About → iOS Version). If Slax says notifications are
blocked, allow them for Slax in the phone's or the browser's settings, then come back.

### 4. What to expect

- A notification for **direct messages**, when someone **mentions you** (@yourname), and for
  **replies in a thread** you are part of. Not for every message in a channel. To mention someone,
  type `@` in the message box and pick them from the list that appears.
- A notification shows **who and where**, never the text of the message.
- While you are using Slax on one device, your other devices stay quiet. A computer left with
  Slax open but untouched for 5 minutes **no longer stops** your phone's notifications.
- Slax **needs the internet**. Without it, it says you are offline and opens again by itself
  when the connection is back. Nothing can be read or sent offline.
- You **stay signed in for about 14 days** after you last used Slax; each use starts the 14
  days again.
- Slax is also a public demo that strangers can try. They can read the **public channels**
  (#general and the others with a #): write family things in the family's **private channel**
  or in direct messages. A conversation with one of those strangers is **erased every night**,
  your messages in it too.
- Those strangers can also **see your real Google name and photo, and whether you are online**
  (in the list of people), and can **send you a direct message**; its notification shows the
  name the stranger chose for themselves. Also erased at 03:00 every night: your replies in a
  thread a stranger started, your messages in a channel a stranger created, and your reactions
  on the demo's sample messages.

### 5. Signing out on a shared device

Account menu → **Sign out**, and wait for the sign-in screen. Your notifications then stop on
that device. Without internet, signing out cannot finish: Slax says "Could not sign out".
Try again once connected.

### 6. Something wrong? Tell us

Write to the person who invited you (in Slax or as you usually do), with:

- the **device** (for example iPhone 13, Samsung Galaxy A52, Windows laptop) and, if you can,
  its system version;
- the **browser** (Safari, Chrome, Edge…) and whether you used the **installed app** (the icon)
  or a browser tab;
- **what you tapped**, what you expected, and what happened instead;
- the **date and time**;
- a **screenshot** if you can.

Never send a password or a code.

### 7. Tasks

At the bottom of the menu, after the direct messages, the **tasks** section holds your to-do
lists.

- **New list** makes a list ("Shopping", "Work"…). Open a list to add a task at the top: type
  it, choose **Private** or **Public**, then **Add task**. Tick a task when it is done; done
  tasks fold away under **Done**. The **···** button on a task renames it, changes who can see
  it, assigns it, moves it or deletes it.
- **Private** (the starting choice) is seen only by you and the person it is for. **Public**
  is seen by everyone in Slax, the demo's strangers included, and so is the name of the list
  it is in. Keep family errands private.
- **For someone else**: type their name under **Assign to** (or **···** → **Assign to…** later).
  It arrives in their **Assigned to me**, with a notification that says who, never the task.
  They can tick it, file it into one of their lists (**···** → **Move to…**) or give it back to
  you (**···** → **Return to** your name). You keep an eye on it under **Assigned by me**.
- **For several people, you included**: pick several names under **Assign to**, and tick **Keep it
  for me too** to keep a copy yourself. Each person gets their own copy: they tick it, file it and
  give it back on their own. Later, **···** → **Also assign to…** adds more people to a task, and
  renaming it or changing who can see it applies to every copy.
- **People's tasks** shows someone's tasks: their public ones, and the private ones you gave
  them.
- No dates, reminders or comments on tasks.

### 8. General Claude

**General Claude** is an AI assistant that is a member of Slax (its name has a small **AI**
badge). Ask it a question, or bring it into a conversation to give its opinion: write
`@General` in a channel (it joins a public channel by itself), or open a direct message with
it. It answers in a thread, in your language, in a few sentences.

- **20 questions a day** each (and 200 a day for everyone together). Past that, it says so
  and you try again tomorrow (the day ends at midnight, Israel time).
- It has **no memory** and no access to anything but the conversation: it does not remember
  yesterday and cannot open files or links. Do not count on it to be right: check what matters.
- **What it reads goes to Anthropic** (the company that makes Claude): the last messages of the
  place where you called it, or the whole thread. Do not call it where there is something you
  would not send to a company, and nobody should write secrets (passwords, ID numbers) there.
- An administrator can switch it off at any time.

### What was tested before you

Tested automatically, on a computer: the app in a desktop browser and in **imitations** of an
iPhone and an Android phone (a program playing the phone). **Never tested before you**: real
iPhones and Android phones, their keyboards, their screens' edges, installing on them, and real
notifications arriving. That is exactly what you are helping to check.

<a id="hebrew"></a>

<div dir="rtl" lang="he">

## עברית

**זו תקופת ניסיון.** Slax הוא צ׳אט למשפחה שאנחנו מנסים יחד. ייתכן שחלק מהדברים עוד לא
עובדים. אם משהו לא תקין, ספרו לנו (חלק 6): כך מתקנים.

### 1. פתיחת Slax והתחברות

1. פותחים את **https://slax.yechpa.com** (או את הכתובת שקיבלתם).
2. מקישים על **המשך עם Google** ובוחרים את חשבון Google שלכם. ל־Slax אין סיסמה משלו.
3. בפעם הראשונה, ספרו למי שהזמין אתכם שהתחברתם. הוא יסמן את החשבון שלכם כחשבון משפחה
   („חבר/ה”). **חכו לאישור שלו לפני שאתם כותבים**: עד אז, מה שתכתבו עלול להימחק בלילה.

### 2. התקנה (פעם אחת בכל מכשיר)

- **iPhone או iPad**: פותחים את הכתובת ב־**Safari**. מקישים על כפתור השיתוף (ריבוע עם חץ;
  בחלק מהגרסאות הוא בתוך הכפתור •••), אחר כך על **הוספה למסך הבית**, ואז על **הוספה**.
  מעכשיו פותחים את Slax **מהסמל** שבמסך הבית, לא מ־Safari. בפעם הראשונה הסמל יבקש להתחבר
  שוב: זה רגיל.
- **Android**: פותחים את הכתובת ב־**Chrome**. פותחים את תפריט הערוצים (☰, למעלה), מקישים על
  השם שלכם בתחתית, ואז על **התקנת Slax**. אם זה לא מופיע: בתפריט ⋮ של Chrome בוחרים
  **התקנת אפליקציה** (או **הוספה למסך הבית**).
- **מחשב**: ב־**Chrome** או ב־**Edge**, לוחצים על סמל ההתקנה בקצה שורת הכתובת (מסך קטן
  עם חץ), ואז על **התקנה**.

### 3. הפעלת התראות (בכל מכשיר)

1. מקישים על השם שלכם בתחתית תפריט הערוצים (תפריט החשבון).
2. מפעילים את **התראות במכשיר הזה**, ועונים **לאשר** (Allow).
3. מקישים על **שליחת בדיקה**: התראה אמורה להופיע תוך כמה שניות.

ב־**iPhone** זה עובד רק באפליקציה המותקנת (שנפתחת מהסמל), ורק עם iOS 16.4 ומעלה (הגדרות ←
כללי ← אודות ← גרסת iOS). אם Slax כותב שההתראות חסומות, מאשרים אותן ל־Slax בהגדרות הטלפון
או הדפדפן, וחוזרים.

### 4. למה לצפות

- התראה על **הודעות ישירות**, כשמישהו **מזכיר אתכם** (@השם‑שלכם), ועל **תגובות בשרשור**
  שאתם חלק ממנו. לא על כל הודעה בערוץ.
- בהתראה רואים **מי ואיפה**, אף פעם לא את תוכן ההודעה.
- כשאתם משתמשים ב־Slax במכשיר אחד, המכשירים האחרים שלכם שקטים. מחשב שבו Slax נשאר פתוח
  בלי שנגעו בו 5 דקות **כבר לא מונע** את ההתראות בטלפון.
- Slax **צריך אינטרנט**. בלי חיבור הוא כותב שאין רשת, ונפתח שוב לבד כשהחיבור חוזר. בלי
  אינטרנט אי אפשר לקרוא או לשלוח.
- **נשארים מחוברים בערך 14 יום** מהשימוש האחרון; כל שימוש מתחיל את 14 הימים מחדש.
- Slax הוא גם הדגמה ציבורית שזרים יכולים לנסות. הם יכולים לקרוא את **הערוצים הציבוריים**
  (‎#general והאחרים עם #): ענייני משפחה כותבים ב**ערוץ הפרטי** של המשפחה או בהודעות ישירות.
  שיחה עם אחד הזרים האלה **נמחקת בכל לילה**, כולל ההודעות שלכם בה.
- הזרים האלה גם **רואים את השם והתמונה האמיתיים שלכם מ־Google, והאם אתם מחוברים** (ברשימת
  האנשים), ויכולים **לשלוח לכם הודעה ישירה**; ההתראה עליה מציגה את השם שהזר בחר לעצמו. עוד נמחק
  בכל לילה ב־03:00: התגובות שלכם בשרשור שזר פתח, ההודעות שלכם בערוץ שזר יצר, והתגובות (אימוג׳י)
  שלכם על הודעות הדוגמה של ההדגמה.

### 5. התנתקות במכשיר משותף

תפריט החשבון ← **התנתקות**, ומחכים למסך ההתחברות. ההתראות שלכם במכשיר הזה נפסקות. בלי
אינטרנט ההתנתקות לא מסתיימת: Slax כותב „ההתנתקות נכשלה”. נסו שוב כשיש חיבור.

### 6. משהו לא עובד? ספרו לנו

כתבו למי שהזמין אתכם (ב־Slax או כרגיל), עם:

- **המכשיר** (למשל iPhone 13, Samsung Galaxy A52, מחשב נייד עם Windows) ואם אפשר גרסת
  המערכת;
- **הדפדפן** (Safari, Chrome, Edge…) והאם השתמשתם ב**אפליקציה המותקנת** (הסמל) או בלשונית
  של הדפדפן;
- **על מה הקשתם**, מה ציפיתם שיקרה ומה קרה בפועל;
- **התאריך והשעה**;
- **צילום מסך** אם אפשר.

אף פעם אל תשלחו סיסמה או קוד.

### 7. משימות

בתחתית התפריט, אחרי ההודעות הישירות, החלק **משימות** מכיל את רשימות המשימות שלכם.

- **רשימה חדשה** יוצרת רשימה („קניות”, „עבודה”…). פותחים רשימה ומוסיפים משימה בראשה: כותבים
  אותה, בוחרים **פרטית** או **ציבורית**, ואז **הוספת משימה**. מסמנים משימה כשהיא בוצעה; המשימות
  שבוצעו מתקפלות תחת **בוצעו**. הכפתור **···** של משימה משנה את שמה, מי רואה אותה, למי היא
  מוקצית, באיזו רשימה היא, או מוחק אותה.
- משימה **פרטית** (הבחירה ההתחלתית) גלויה רק לכם ולמי שהיא בשבילו. משימה **ציבורית** גלויה לכל
  מי שב־Slax, כולל הזרים של ההדגמה, וכך גם שם הרשימה שהיא בה. ענייני משפחה משאירים פרטיים.
- **בשביל מישהו אחר**: כותבים את שמו תחת **הקצאה אל** (או אחר כך **···** ← **הקצאה אל…**).
  היא מגיעה אצלו ל**הוקצו אליי**, עם התראה שאומרת ממי, אף פעם לא את המשימה. הוא יכול לסמן
  אותה, להעביר אותה לאחת הרשימות שלו (**···** ← **העברה אל…**) או להחזיר אותה אליכם (**···** ←
  **החזרה אל** והשם שלכם). אתם עוקבים אחריה ב**הוקצו על ידיי**.
- **בשביל כמה אנשים, גם אתם**: בוחרים כמה שמות תחת **הקצאה אל**, ומסמנים **לשמור אותה גם לעצמי**
  כדי להשאיר עותק אצלכם. כל אחד מקבל עותק משלו: הוא מסמן אותו, מארגן אותו ומחזיר אותו בעצמו.
  אחר כך **···** ← **הקצאה גם אל…** מוסיף אנשים למשימה; שינוי שם או חשיפה חל על כל העותקים.
- **משימות של אחרים** מראה את המשימות של מישהו: הציבוריות, והפרטיות שאתם נתתם לו.
- אין תאריכים, תזכורות או תגובות על משימות.

### 8. General Claude

**General Claude** הוא עוזר בינה מלאכותית שהוא חבר ב-Slax (ליד שמו תג קטן **AI**). אפשר לשאול אותו שאלה,
או להזמין אותו לשיחה כדי שיחווה דעה: כותבים `@General` בערוץ (הוא מצטרף לבד לערוץ ציבורי),
או פותחים אתו הודעה ישירה. הוא עונה בשרשור, בשפה שלכם, בכמה משפטים.

- **20 שאלות ביום** לכל אחד (ו-200 ביום לכולם יחד). אחרי זה הוא אומר זאת, וחוזרים מחר (היום
  מסתיים בחצות, שעון ישראל).
- אין לו **זיכרון** ואין לו גישה לשום דבר מלבד השיחה: הוא לא זוכר את אתמול ולא יכול לפתוח קבצים או קישורים.
  אל תסמכו שהוא צודק: בדקו מה שחשוב.
- **מה שהוא קורא נשלח ל-Anthropic** (החברה שמפתחת את Claude): ההודעות האחרונות במקום שבו קראתם לו,
  או כל השרשור. אל תקראו לו היכן שיש דבר שלא הייתם שולחים לחברה, ואל תכתבו שם סודות (סיסמאות, מספרי זהות).
- מנהל יכול לכבות אותו בכל רגע.

### מה נבדק לפניכם

נבדק אוטומטית, במחשב: האפליקציה בדפדפן של מחשב וב**חיקויים** של iPhone ושל טלפון Android
(תוכנה שמעמידה פנים שהיא הטלפון). **לא נבדק לפניכם**: טלפונים אמיתיים, המקלדות שלהם, קצוות
המסך, ההתקנה עליהם והגעה של התראות אמיתיות. בדיוק את זה אתם עוזרים לבדוק.

</div>

<a id="francais"></a>

## Français

**C'est un essai.** Slax est une messagerie pour la famille que nous essayons ensemble.
Certaines choses peuvent encore mal marcher ; quand c'est le cas, dites-le-nous (partie 6) :
c'est comme ça qu'on corrige.

### 1. Ouvrir Slax et se connecter

1. Ouvrez **https://slax.yechpa.com** (ou l'adresse qu'on vous a envoyée).
2. Touchez **Continuer avec Google** et choisissez votre compte Google. Slax n'a pas de mot de
   passe à lui.
3. La première fois, prévenez la personne qui vous a invité que vous êtes connecté. Elle
   marque votre compte comme compte de la famille (« membre »). **Attendez son accord avant
   d'écrire** : d'ici là, ce que vous écrivez peut être effacé pendant la nuit.

### 2. L'installer (une fois sur chaque appareil)

- **iPhone ou iPad** : ouvrez l'adresse dans **Safari**. Touchez le bouton Partager (un carré
  avec une flèche ; selon la version, il est sous le bouton •••), puis **Sur l'écran
  d'accueil**, puis **Ajouter**. Ensuite, ouvrez toujours Slax **depuis son icône**, pas depuis
  Safari. L'icône vous redemande de vous connecter une fois : c'est normal.
- **Android** : ouvrez l'adresse dans **Chrome**. Ouvrez le menu des canaux (☰, en haut),
  touchez votre nom tout en bas, puis **Installer Slax**. S'il n'y est pas : menu ⋮ de Chrome,
  puis **Installer l'application** (ou **Ajouter à l'écran d'accueil**).
- **Ordinateur** : dans **Chrome** ou **Edge**, cliquez sur l'icône d'installation au bout de la
  barre d'adresse (un petit écran avec une flèche), puis **Installer**.

### 3. Activer les notifications (sur chaque appareil)

1. Touchez votre nom en bas du menu des canaux (le menu du compte).
2. Activez **Notifications sur cet appareil** et répondez **Autoriser**.
3. Touchez **Envoyer un test** : une notification doit s'afficher en quelques secondes.

Sur **iPhone**, cela ne marche que dans l'application installée (ouverte depuis son icône) et
avec iOS 16.4 ou plus récent (Réglages → Général → Informations → Version d'iOS). Si Slax dit
que les notifications sont bloquées, autorisez-les pour Slax dans les réglages du téléphone ou
du navigateur, puis revenez.

### 4. À quoi s'attendre

- Une notification pour les **messages directs**, quand quelqu'un **vous mentionne**
  (@votreprénom) et pour les **réponses dans un fil** auquel vous participez. Pas pour chaque
  message d'un canal. Pour mentionner quelqu'un, tapez `@` dans la zone de message et choisissez
  la personne dans la liste qui apparaît.
- Une notification dit **qui et où**, jamais le texte du message.
- Pendant que vous utilisez Slax sur un appareil, les autres restent silencieux. Un ordinateur
  resté avec Slax ouvert sans qu'on y touche depuis 5 minutes **n'empêche plus** les
  notifications du téléphone.
- Slax **a besoin d'internet**. Sans connexion, il le dit et se rouvre tout seul quand elle
  revient. Rien ne se lit ni ne s'envoie hors ligne.
- Vous **restez connecté environ 14 jours** après votre dernière utilisation ; chaque
  utilisation relance les 14 jours.
- Slax est aussi une démo publique que des inconnus peuvent essayer. Ils peuvent lire les
  **canaux publics** (#general et les autres avec un #) : écrivez les affaires de famille dans
  le **canal privé** de la famille ou en messages directs. Une conversation avec l'un de ces
  inconnus est **effacée chaque nuit**, vos messages compris.
- Ces inconnus peuvent aussi **voir votre vrai nom Google, votre photo et si vous êtes en
  ligne** (dans la liste des personnes), et **vous envoyer un message direct** ; sa notification
  affiche le nom que l'inconnu s'est choisi. Effacés aussi chaque nuit à 3 h : vos réponses dans
  un fil lancé par un inconnu, vos messages dans un canal créé par un inconnu, et vos réactions
  sur les messages d'exemple de la démo.

### 5. Se déconnecter sur un appareil partagé

Menu du compte → **Se déconnecter**, et attendez l'écran de connexion. Vos notifications
s'arrêtent alors sur cet appareil. Sans internet, la déconnexion ne peut pas aboutir : Slax
affiche « Impossible de se déconnecter ». Réessayez une fois connecté.

### 6. Un problème ? Dites-le-nous

Écrivez à la personne qui vous a invité (dans Slax ou comme d'habitude), avec :

- l'**appareil** (par exemple iPhone 13, Samsung Galaxy A52, portable Windows) et si possible
  la version du système ;
- le **navigateur** (Safari, Chrome, Edge…) et si vous utilisiez l'**application installée**
  (l'icône) ou un onglet du navigateur ;
- **ce que vous avez touché**, ce que vous attendiez et ce qui s'est passé ;
- la **date et l'heure** ;
- une **capture d'écran** si possible.

N'envoyez jamais de mot de passe ni de code.

### 7. Tâches

En bas du menu, après les messages directs, la rubrique **tâches** contient vos listes de
choses à faire.

- **Nouvelle liste** crée une liste (« Courses », « Boulot »…). Ouvrez une liste pour ajouter
  une tâche en haut : tapez-la, choisissez **Privée** ou **Publique**, puis **Ajouter la
  tâche**. Cochez une tâche quand elle est faite ; les tâches faites se replient sous
  **Terminées**. Le bouton **···** d'une tâche la renomme, change qui la voit, l'assigne, la
  déplace ou la supprime.
- **Privée** (le choix de départ) : vue seulement par vous et la personne à qui elle est
  confiée. **Publique** : vue par tout le monde dans Slax, inconnus de la démo compris, comme le
  nom de la liste qui la contient. Gardez les affaires de famille en privé.
- **Pour quelqu'un d'autre** : tapez son nom sous **Assigner à** (ou plus tard **···** →
  **Assigner à…**). Elle arrive dans ses **Assignées à moi**, avec une notification qui dit de
  qui, jamais la tâche. La personne peut la cocher, la ranger dans une de ses listes (**···** →
  **Déplacer vers…**) ou vous la rendre (**···** → **Rendre à** votre nom). Vous la suivez dans
  **Assignées par moi**.
- **Pour plusieurs personnes, vous comprise** : choisissez plusieurs noms sous **Assigner à**, et
  cochez **La garder aussi pour moi** pour en garder une copie. Chacun reçoit sa propre copie : il
  la coche, la range et la rend de son côté. Plus tard, **···** → **Assigner aussi à…** ajoute
  des personnes à une tâche ; la renommer ou changer qui la voit s'applique à toutes les copies.
- **Tâches des autres** montre les tâches de quelqu'un : ses tâches publiques, et les privées
  que vous lui avez confiées.
- Pas de dates, de rappels ni de commentaires sur les tâches.

### 8. General Claude

**General Claude** est un assistant d'intelligence artificielle, membre de Slax (son nom porte un petit
badge **AI**). Posez-lui une question, ou invitez-le dans une conversation pour qu'il donne son avis :
écrivez `@General` dans un canal (il rejoint de lui-même un canal public), ou ouvrez un message direct
avec lui. Il répond dans un fil, dans votre langue, en quelques phrases.

- **20 questions par jour** chacun (et 200 par jour pour tout le monde ensemble). Au-delà, il le dit
  et vous réessayez demain (la journée s'arrête à minuit, heure d'Israël).
- Il n'a **aucune mémoire** et ne voit rien d'autre que la conversation : il ne se souvient pas d'hier
  et ne peut ouvrir ni fichier ni lien. Ne comptez pas sur lui pour avoir raison : vérifiez ce qui compte.
- **Ce qu'il lit part chez Anthropic** (l'entreprise qui fait Claude) : les derniers messages de l'endroit
  où vous l'appelez, ou tout le fil. Ne l'appelez pas là où il y a quelque chose que vous n'enverriez pas
  à une entreprise, et n'y écrivez pas de secrets (mots de passe, numéros d'identité).
- Un administrateur peut l'éteindre à tout moment.

### Ce qui a été testé avant vous

Testé automatiquement, sur un ordinateur : l'application dans un navigateur d'ordinateur et
dans des **imitations** d'iPhone et de téléphone Android (un programme qui joue le téléphone).
**Jamais testé avant vous** : de vrais iPhone et téléphones Android, leurs claviers, les bords de
leur écran, l'installation et l'arrivée de vraies notifications. C'est justement ce que vous
nous aidez à vérifier.
