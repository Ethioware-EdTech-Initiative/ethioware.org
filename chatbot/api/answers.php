<?php
/**
 * Reviewed answers. These are shown exactly as written, before any language model is asked.
 *
 * Each entry: 'q' = the question shown on suggestion buttons, 'also' = other ways people ask it, 'a' = the answer.
 * Optional: 'action' => 'refer_apply' adds the application button, 'program' records interest,
 * 'chips' => ids offered next, 'gated' => true means only after name and email were given.
 *
 * Keep the facts in step with chatbot/knowledge/*.md. Never write prices, dates, discounts or "free".
 * To add a question people keep asking, add it here and run: php ci/chatbot-content-test.php
 */

const CHATBOT_PRICE_REPLY = "Pricing changes each cohort. Please contact info@ethioware.org for the current details.";

return [
    // ---- Finding a program ----
    'programs' => [
        'q' => 'What programs do you offer?',
        'also' => ['Explore programs', 'Which courses are available?', 'What can I study?', 'What are the pre-trainings?', 'List of programs', 'What subjects do you teach?', 'Tell me about your programs', 'I am interested in your courses', 'What is a pre-training?'],
        'a' => "There are four online pre-trainings, each eight weeks long: Software Engineering Basics, Engineering Basics, Medicine Basics and Law Basics. They introduce a field so you can decide whether it suits you before committing to a degree.\n\nThere is also the Research Scholars Program, a sixteen-week research mentorship with its own signup at /research-scholars.",
        'chips' => ['software', 'engineering', 'medicine', 'law', 'research'],
    ],
    'software' => [
        'q' => 'Software Engineering Basics',
        'also' => ['Tell me about Software Engineering Basics', "I'm interested in Software Engineering Basics.", 'Do you teach programming?', 'Do you teach coding?', 'software engineering course', 'computer science program', 'What will I learn in software engineering?', 'learn python web development'],
        'a' => "Software Engineering Basics covers AP Computer Science topics, how the Internet works, algorithms, Python, and an introduction to web development and databases. Expert sessions show what the job is like day to day. It runs online for eight weeks.",
        'action' => 'refer_apply', 'program' => 'Software Engineering Basics',
    ],
    'engineering' => [
        'q' => 'Engineering Basics',
        'also' => ['Tell me about Engineering Basics', "I'm interested in Engineering Basics.", 'electrical engineering robotics course', 'What will I learn in engineering?', 'Do you teach engineering?'],
        'a' => "Engineering Basics covers AP Calculus, introductory Python, electrical engineering, circuits, signals and robotics, with expert sessions that connect them to engineering careers. It runs online for eight weeks.",
        'action' => 'refer_apply', 'program' => 'Engineering Basics',
    ],
    'medicine' => [
        'q' => 'Medicine Basics',
        'also' => ['Tell me about Medicine Basics', "I'm interested in Medicine Basics.", 'I want to be a doctor', 'biology chemistry course', 'What will I learn in medicine?', 'Do you teach medicine?'],
        'a' => "Medicine Basics covers AP Biology and AP Chemistry: cells, genetics, chemical reactions, kinetics and thermodynamics. Career sessions introduce the health professions. It runs online for eight weeks.",
        'action' => 'refer_apply', 'program' => 'Medicine Basics',
    ],
    'law' => [
        'q' => 'Law Basics',
        'also' => ['Tell me about Law Basics', "I'm interested in Law Basics.", 'I want to be a lawyer', 'What will I learn in law?', 'Do you teach law?'],
        'a' => "Law Basics covers AP U.S. Government material: how democracies and institutions work, civil liberties, civil rights and political participation. It is an introduction to the field, not training in Ethiopian law. It runs online for eight weeks.",
        'action' => 'refer_apply', 'program' => 'Law Basics',
    ],
    'research' => [
        'q' => 'Research Scholars Program',
        'also' => ['Tell me about Research Scholars', "I'm interested in Research Scholars Program.", 'How do I apply for Research Scholars?', 'How do I join the research program?', 'What is the Research Scholars Program?', 'research mentorship', 'How do I write a research paper with you?'],
        'a' => "Research Scholars is a sixteen-week mentorship that takes you from research foundations to a completed paper and a symposium presentation. You do not need earlier research experience.\n\nIt has its own signup, separate from the pre-trainings. Read more and register your interest at /research-scholars.",
        'program' => 'Research Scholars Program',
    ],
    'which' => [
        'q' => 'Which program is right for me?',
        'also' => ['Help me choose a program', 'I am not sure which course to pick', "I don't know which program to choose", 'What should I study?', 'Which track fits me?'],
        'a' => "Think about which of these you enjoy most: building with code, solving physical and mathematical problems, understanding the human body, or debating rules and society. Pick one below to see what it covers. Finding out that a field is not for you is a good result too.",
        'program' => 'Unsure',
        'chips' => ['software', 'engineering', 'medicine', 'law', 'research'],
    ],
    'two-programs' => [
        'q' => 'Can I join two programs at once?',
        'also' => ['Can I apply to two programs?', 'Can I take more than one course?', 'Can I combine tracks?', 'multiple programs at the same time'],
        'a' => "Ask the team before you apply for two tracks, so they can advise you on the workload and what is available: info@ethioware.org.",
    ],

    'change-track' => [
        'q' => 'Can I change my program after applying?',
        'also' => ['Can I switch tracks?', 'Can I change my track after enrolling?', 'I chose the wrong program', 'switch to another course'],
        'a' => "Ask the team as early as you can, because it depends on the cohort and how far it has got. Email info@ethioware.org from your registered address and name both programs.",
    ],

    // ---- Applying ----
    'apply' => [
        'q' => 'How do I apply?',
        'also' => ['How to register', 'Where can I sign up?', 'How do I enroll?', 'How do I join?', 'I want to apply', 'application form', 'How do I apply to a pre-training?', 'What is the application process?', 'How do I register for a course?'],
        'a' => "For a pre-training, fill in the form at /apply and choose your program. The team then confirms your eligibility and which cohort you can join, and contacts you with the next steps.\n\nResearch Scholars has a separate signup at /research-scholars.",
        'action' => 'refer_apply',
    ],
    'eligibility' => [
        'q' => 'Who can apply?',
        'also' => ['Am I eligible?', 'What are the requirements?', 'What is the age limit?', 'How old do I have to be?', 'Do I need a certain GPA?', 'eligibility criteria', 'Who is it for?', 'Can a university student apply?', 'Can grade 12 students apply?', 'requirements to apply'],
        'a' => "The programs are for learners aged 18 or older who are exploring what to study or do next. The team confirms the academic requirements for the current intake after you apply. If you are unsure whether you qualify, email info@ethioware.org.",
    ],
    'outside-ethiopia' => [
        'q' => 'Can I join from outside Ethiopia?',
        'also' => ['Can international students apply?', 'Is it only for Ethiopians?', 'I live in another country', 'Can I join from abroad?', 'Do you accept students from Kenya?'],
        'a' => "The pre-trainings are fully online, so ask the team about joining from where you live: info@ethioware.org. Research Scholars is for Ethiopian learners.",
    ],
    'start-date' => [
        'q' => 'When does the next cohort start?',
        'also' => ['When does the program start?', 'When is the next intake?', 'start date', 'What is the application deadline?', 'When can I start?', 'Is registration open?', 'Are applications open now?', 'When do classes begin?'],
        'a' => "Admissions are rolling: apply at /apply and the team places you in an available cohort. They confirm the exact start date with you. To ask about the next one before applying, email info@ethioware.org.",
    ],
    'after-apply' => [
        'q' => 'What happens after I apply?',
        'also' => ['I applied but have not heard back', 'What is the next step after applying?', 'I submitted my application', 'What is my application status?', 'When will I hear back?', 'Was my application accepted?', 'no response to my application'],
        'a' => "The team checks your application, confirms your place and sends you the next steps. Once your registration and payment are verified, you get access to Ethioware Learning and a welcome email with your dates.\n\nI can't look up individual applications. For yours, email info@ethioware.org from the address you applied with.",
    ],
    'price' => [
        'q' => 'How much does it cost?',
        'also' => ['What is the price?', 'What are the fees?', 'Is it free?', 'How much is the course?', 'What is your pricing?', 'tuition fee', 'Is it free to apply?', 'How much do I have to pay?', 'Do I have to pay?', 'What are the fees for students?', 'How much does the program cost?', 'Is there a registration fee?'],
        'a' => CHATBOT_PRICE_REPLY,
    ],
    'pay' => [
        'q' => 'How do I pay?',
        'also' => ['Where do I send my payment?', 'payment methods', 'How can I make the payment?', 'Can I pay with telebirr?', 'Where is the payment page?', 'I paid, what now?', 'I sent my receipt'],
        'a' => "Once you have been accepted, follow the payment instructions at /pay. The team verifies each payment and then opens your access. Please don't send receipts or transaction numbers in this chat; for a payment problem, email info@ethioware.org.",
    ],
    'aid' => [
        'q' => 'Is there financial aid?',
        'also' => ['Do you offer scholarships?', 'Can I get a discount?', 'I cannot afford it', 'Do you have financial support for students?', 'scholarship for students', 'Is there help with fees?'],
        'a' => "Pricing and any support change with each cohort, so I can't promise anything here. Email info@ethioware.org, explain your situation, and the team will tell you what is available now.",
    ],
    'refund' => [
        'q' => 'Can I get a refund or move to a later cohort?',
        'also' => ['refund policy', 'I want my money back', 'Can I defer?', 'Can I postpone to the next cohort?', 'I want to withdraw', 'How do I cancel?', 'Can I get a refund?'],
        'a' => "Both are decided case by case. Email info@ethioware.org from your registered address, say which one you need and why, and the team will reply to you directly.",
    ],

    // ---- How it works ----
    'duration' => [
        'q' => 'How long is a pre-training?',
        'also' => ['How long does the program take?', 'How many weeks is it?', 'program duration', 'How many months is the course?', 'How long are the courses?'],
        'a' => "Eight weeks. Weeks 1 to 7 are the curriculum, including your capstone, and graduation is in Week 8. Research Scholars is longer: sixteen weeks.",
    ],
    'online' => [
        'q' => 'Is it online or in person?',
        'also' => ['Is the program online?', 'Where are classes held?', 'Do I have to come to Addis Ababa?', 'Is it remote?', 'physical classes location', 'Are the sessions live?'],
        'a' => "The pre-trainings are fully online, on Ethioware Learning (https://lms.ethioware.org). Expert sessions are recorded so you can watch when it suits you, and there are catch-up sessions during the cohort. You do need to attend the online graduation in Week 8.",
    ],
    'weekly' => [
        'q' => 'What does a normal week look like?',
        'also' => ['How does the program work?', 'How does learning work?', 'What will I do each week?', 'weekly schedule', 'How is the course structured?', 'Is it self-paced?', 'Is Khan Academy self-paced?'],
        'a' => "Each week opens on Monday with Khan Academy units and an expert session with a short quiz. You work at your own pace and finish by Sunday at 23:59, Addis Ababa time. You can ask questions in your cohort chat at any time.\n\nWeek 6 is for catching up, Week 7 is your capstone, and you graduate in Week 8.",
    ],
    'equipment' => [
        'q' => 'What do I need to take part?',
        'also' => ['Do I need a laptop?', 'Can I use my phone?', 'What equipment do I need?', 'Do I need a computer?', 'Do I need experience?', 'Do I need to know programming before?', 'internet connection requirement', 'prerequisites'],
        'a' => "You need internet access, an email address and a Khan Academy account; the welcome steps explain how to set it up. The courses are introductory and start from the basics. If you only have a phone or your connection is slow, ask info@ethioware.org how that would work for your track.",
    ],
    'khan' => [
        'q' => 'How is Khan Academy used?',
        'also' => ['What is Khan Academy for?', 'Do I need Khan Academy?', 'Are Khan Academy quizzes mandatory?', 'How many energy points do I need?', 'Khan Academy target', 'Do I need to finish Khan Academy?'],
        'a' => "Khan Academy provides the weekly reading and practice. The assigned units and their quizzes count towards your score. There is no fixed number of energy points: your Khan score is your progress on the assigned units compared with the top scorer in your cohort.",
    ],
    'certificate' => [
        'q' => 'Will I get a certificate?',
        'also' => ['Do you give certificates?', 'When do I get my certificate?', 'certificate of completion', 'Where is my certificate?', 'How do I download my certificate?', 'I have not received my certificate', 'How do I earn a certificate?'],
        'a' => "Yes, when you complete the program: submit your capstone, attend graduation and have your final score approved. Your certificate is then sent by email and kept in your account at https://lms.ethioware.org. If yours is missing or has a mistake, email info@ethioware.org.",
    ],
    'verify' => [
        'q' => 'How do I verify a certificate?',
        'also' => ['Is this certificate real?', 'check a certificate', 'certificate verification', 'How can an employer verify my certificate?', 'Is my certificate valid?'],
        'a' => "Scan the QR code on the certificate, or open ethioware.org/ followed by the certificate code. If the page doesn't appear, email the code to info@ethioware.org.",
    ],
    'recognition' => [
        'q' => 'Is this a degree or a professional qualification?',
        'also' => ['Is the certificate accredited?', 'Is it recognized by universities?', 'Will this help me get into university?', 'Does it guarantee a job?', 'Is it an accredited program?', 'Will I get a job after?'],
        'a' => "No. These are introductory programs that help you choose a direction. The certificate shows that you completed one; it is not a degree or a licence, and it doesn't guarantee university admission or a job.",
    ],

    // ---- Enrolled learners ----
    'signin' => [
        'q' => "I can't sign in to Ethioware Learning",
        'also' => ['How do I log in?', 'Where do I log in to the LMS?', 'I cannot log in', 'login problem', 'I forgot my password', 'Where is the LMS?', 'How do I access my course?', 'student portal', 'LMS link', 'How do I sign in?', 'Is Jiret still used?', 'Jiret login'],
        'a' => "Go to https://lms.ethioware.org/signin and use the same email you registered with. If your courses don't appear, or you can't get in, email info@ethioware.org from that address. Please never share a password or a sign-in code in this chat.",
    ],
    'khan-signin' => [
        'q' => "I can't sign in to Khan Academy",
        'also' => ['Khan Academy login problem', 'I cannot access Khan Academy', 'Should I create a new Khan Academy account?', 'My Khan Academy account is not working', 'I forgot my Khan Academy password'],
        'a' => "Please don't create a second Khan Academy account: progress on an account that isn't linked to your class can't be scored. Report the problem from the Khan page at https://lms.ethioware.org and include the email you used to join the class.",
    ],
    'deadline' => [
        'q' => "When is each week's work due?",
        'also' => ['What is the weekly deadline?', 'When is my assignment due?', 'When is the quiz due?', 'deadline for this week', 'When do I submit my work?'],
        'a' => "On Sunday at 23:59, Addis Ababa time. Each week opens on Monday, and the exact date is shown on every week card at https://lms.ethioware.org.",
    ],
    'extension' => [
        'q' => 'Can I get a deadline extension?',
        'also' => ['I need more time', 'How do I ask for an extension?', 'Can I submit late?', 'extend my deadline', 'I missed the deadline', 'Can I have extra time?'],
        'a' => "Yes. Every pre-training learner has one self-service extension: press \"Give me more time\" on the week or item at https://lms.ethioware.org and your due date moves straight away. The page shows how many days you get and which weeks it covers.\n\nIt doesn't cover Week 1, the capstone or graduation. If you have already used it, choose \"Need more time?\" and explain; the Program Lead decides.",
    ],
    'behind' => [
        'q' => 'What if I fall behind?',
        'also' => ['I am behind', 'I missed a week', 'How do I catch up?', 'I missed several weeks', 'What if I miss a class?', 'What is a catch-up session?'],
        'a' => "Your dashboard at https://lms.ethioware.org lists overdue items in the order to tackle them. Week 6 has no new required Khan Academy work, so you can catch up then, and there are catch-up sessions during the cohort. You can also use your one deadline extension.",
    ],
    'score' => [
        'q' => 'How is my score calculated?',
        'also' => ['How am I graded?', 'How is the final score calculated?', 'grading system', 'What is my score?', 'How is my rank decided?', 'What is my rank?', 'Are there exams?', 'Is there an exam?', 'Where can I see my grade?', 'When will I get my results?'],
        'a' => "For pre-trainings, two parts count equally: your expert-session quizzes, and your Khan Academy progress compared with the top scorer in your cohort. Your own score and rank are under My progress at https://lms.ethioware.org. I can't see anyone's scores.",
    ],
    'letter' => [
        'q' => 'Can I get a recommendation letter?',
        'also' => ['How do I request a recommendation letter?', 'reference letter for university', 'I need a letter of recommendation', 'Who writes recommendation letters?'],
        'a' => "You can ask for one at any time, even after your cohort has ended. At https://lms.ethioware.org open My progress, then Request a letter, and say what it is for, who it is addressed to and when you need it. The Education Lead decides and writes it from your record, so a letter isn't guaranteed.",
    ],
    'capstone' => [
        'q' => 'What is the capstone?',
        'also' => ['capstone project', 'What do I present at graduation?', 'final project', 'Are the slides the same as the capstone?', 'When is the capstone due?'],
        'a' => "The capstone shows what you took from the program. You submit it in Week 7 and present it with slides at graduation in Week 8. The slides and the capstone are the same piece of work.",
    ],
    'graduation' => [
        'q' => 'Do I have to attend graduation?',
        'also' => ['Is graduation mandatory?', 'When is graduation?', 'What if I miss graduation?', 'Must the presentation be in English?', 'graduation ceremony', 'presentation language'],
        'a' => "Yes. Graduation is online in Week 8, and you need to attend and present in English to complete the program. The recording doesn't replace attending. If you have a problem with the time or your connection, tell the team early through Help at https://lms.ethioware.org.",
    ],
    'recordings' => [
        'q' => 'Are sessions recorded?',
        'also' => ['Can I watch the recordings later?', 'Where are the videos?', 'Where can I find the expert sessions?', 'recorded sessions'],
        'a' => "Yes. Expert sessions stay available at https://lms.ethioware.org for your whole cohort, catch-up recordings are posted there, and the graduation recording is shared afterwards.",
    ],
    'lms-down' => [
        'q' => 'What if the learning platform is down?',
        'also' => ['The LMS is not working', 'website is down', 'The LMS is not loading', 'platform outage'],
        'a' => "Use the links and PDF in Monday's email to keep working. Nobody is penalised for an outage. If it only affects you, email info@ethioware.org and describe what you see.",
    ],

    // ---- Everything else ----
    'internship' => [
        'q' => 'Do you offer internships?',
        'also' => ['Can I work with Ethioware?', 'internship opportunities', 'How do I become an ambassador?', 'Are you hiring?', 'job at Ethioware', 'How do I get an internship?'],
        'a' => "Selected people can join as interns or ambassadors, with an application and an interview. Completing a course doesn't guarantee a place. Ask what is open now at info@ethioware.org.",
    ],
    'mentor' => [
        'q' => 'How do I become a mentor?',
        'also' => ['I want to volunteer', 'Can I mentor students?', 'How can I be an expert speaker?', 'volunteer with Ethioware', 'I want to be a mentor'],
        'a' => "Thank you for offering! Tell us about yourself at /support and the team will contact you about what's involved. Research Scholars mentors give about four hours a week for part of the program.",
    ],
    'about' => [
        'q' => 'What is Ethioware?',
        'also' => ['Who are you?', 'Tell me about Ethioware', 'What does Ethioware do?', 'Where are you located?', 'Where is Ethioware based?', 'What is your mission?', 'Who runs Ethioware?', 'Is Ethioware legit?', 'about the organization'],
        'a' => "Ethioware EdTech Initiative is an education organisation based in Addis Ababa. It connects young people with professionals who explain their field, so they can choose a career on purpose. The goal is to guide 200,000 African youth to intentionally chosen careers by 2040.",
        'chips' => ['programs', 'apply', 'mentor'],
    ],
    'contact' => [
        'q' => 'How do I contact the team?',
        'also' => ['Can I talk to a person?', 'What is your email address?', 'phone number', 'I want to speak to someone', 'human support', 'contact information', 'Where is your office?', 'customer service'],
        'a' => "Email info@ethioware.org, or parents@ethioware.org if you are a parent. If you are already enrolled in a pre-training, use Help at https://lms.ethioware.org to send the team a private question.",
    ],
    'community' => [
        'q' => 'Is there a Telegram group?',
        'also' => ['Telegram group link', 'Telegram channel', 'How do I join the cohort chat?', 'Where do I chat with other students?', 'WhatsApp group', 'student group chat', 'social media pages'],
        'a' => "Pre-training cohorts chat inside Ethioware Learning: open Chat at https://lms.ethioware.org after you sign in. For general news, follow the public Telegram channel at https://t.me/ethioware.",
    ],
    'parent' => [
        'q' => "I'm a parent. Who can help me?",
        'also' => ['parent support', 'My son wants to join', 'My daughter wants to join', 'Can parents contact you?', 'my child'],
        'a' => "Please write to parents@ethioware.org and the team will answer your questions directly.",
    ],
    'privacy' => [
        'q' => 'What happens to what I type here?',
        'also' => ['Do you store my data?', 'Is this chat private?', 'privacy policy', 'Who can read this chat?', 'delete my data', 'Is my data safe?'],
        'a' => "Ethioware keeps chat transcripts so the team can follow up and improve the answers. Please leave out personal details such as passwords or payment information. The full policy, including how to ask for deletion, is at /privacy.",
    ],
    'bot' => [
        'q' => 'Are you a real person?',
        'also' => ['Are you a bot?', 'Are you a robot?', 'Are you AI?', 'Am I talking to a human?', 'Who am I talking to?'],
        'a' => "No, I'm an automated assistant. I answer common questions about Ethioware and can make mistakes. To reach a person, email info@ethioware.org.",
    ],
    'language' => [
        'q' => 'Do you speak Amharic?',
        'also' => ['Can I ask in Amharic?', 'Is the program in English?', 'What language is the course in?', 'Afaan Oromo'],
        'a' => "I can only answer in English, and the programs are taught in English. For help in another language, email info@ethioware.org.",
    ],

    'hello' => [
        'q' => 'Hello',
        'also' => ['Hi', 'Hey', 'Hi there', 'Hello there', 'Selam', 'Good morning', 'Good afternoon', 'Good evening', 'How are you?', 'Can you help me?', 'I have a question', 'Help'],
        'a' => "Hello! Ask me about our programs, applying, or how the courses work.",
        'chips' => ['programs', 'apply', 'duration', 'contact'],
    ],
    'thanks' => [
        'q' => 'Thank you',
        'also' => ['Thanks', 'Thanks a lot', 'Thank you so much', 'Thank you very much', 'ok thanks', 'okay thank you', 'Great, thanks', 'Ok', 'Okay', 'Bye', 'Goodbye'],
        'a' => "You're welcome. Ask me anything else whenever you like.",
    ],

    // ---- Partnerships: only after name and email were given ----
    'partnership' => [
        'gated' => true,
        'q' => 'Partnering with Ethioware', 'also' => ['How can my organisation partner with you?', 'partnership'],
        'a' => "Thank you. Ethioware works with schools and universities, community organisations, education technology providers and companies that host interns. Send a short introduction and what you have in mind to admin@ethioware.org, and the partnerships team will take it from there. They also have the details you just shared.",
    ],
    'donation' => [
        'gated' => true,
        'q' => 'Sponsoring or donating', 'also' => ['How can I sponsor a learner?', 'How do I donate?'],
        'a' => "Thank you. Please use the form at /support to say how you would like to help. The team will confirm the current options with you directly; they also have the details you just shared.",
    ],
    'investment' => [
        'gated' => true,
        'q' => 'Investment and grants', 'also' => ['grant funding', 'investment in Ethioware'],
        'a' => "Thank you. Please send proposals to admin@ethioware.org. Terms are only discussed directly with the team, who also have the details you just shared.",
    ],
];
