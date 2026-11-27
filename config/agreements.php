<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Reference Prefix
    |--------------------------------------------------------------------------
    |
    | Agreements are quoted by reference in messages, in email and on paper, so
    | they need a short human-readable identifier rather than a database id.
    | The year and a sequence are appended: SDPC-2026-014.
    |
    */

    'reference_prefix' => env('AGREEMENT_REFERENCE_PREFIX', 'SDPC'),

    /*
    |--------------------------------------------------------------------------
    | Acknowledgements
    |--------------------------------------------------------------------------
    |
    | The statements each party ticks before signing. Both sides must tick all
    | of them — a signature with anything missing is refused, because a partial
    | acknowledgement is not an agreement.
    |
    | The keys are stored on the signature row, so changing one here does not
    | rewrite what somebody already agreed to; add a new key instead and let
    | the old signatures keep their own record.
    |
    | `acknowledgements` go with the Memorandum of Agreement below, which every
    | new agreement uses. `clause_acknowledgements` stay for the agreements
    | somebody signed under the earlier clauses (AgreementTemplate::Clauses).
    |
    */

    'acknowledgements' => [
        'moa_responsibilities' => 'I understand and agree to my responsibilities set out in this memorandum.',
        'moa_scope' => 'I understand that major updates or features beyond the approved scope need a separate written agreement and additional payment.',
        'moa_confidentiality' => 'I agree to protect sensitive information shared during the project.',
        'moa_duration' => 'I understand this agreement remains valid until the team passes Capstone 2, unless ended earlier by mutual consent.',
    ],

    'clause_acknowledgements' => [
        'intellectual_property' => 'I understand and agree to the intellectual property terms set out in this agreement.',
        'availability' => 'I confirm that this project timeline aligns with my academic availability.',
        'confidentiality' => 'I agree to maintain confidentiality of all client proprietary information.',
        'schedule' => 'I commit to the milestone schedule and delivery dates outlined above.',
    ],

    /*
    |--------------------------------------------------------------------------
    | SDPC Memorandum of Agreement
    |--------------------------------------------------------------------------
    |
    | The wording of every new agreement: the SDPC MOA template, sections I to
    | X, word for word (resources/documents/sdpc-memorandum-of-agreement.pdf is
    | the blank form). Nobody edits this text on the site. The blanks are
    | filled from the agreement by PresentAgreement:
    |
    |   :ca1                 CA1, the Contracting Agency: the Client
    |                        Representative, the client account's name
    |   :ca2                 CA2, the Customer Agency: the Student
    |                        Representative, the student account's name
    |   :ca1_representative  the same client account name (the individual at CA1)
    |   :ca2_representative  the same student account name (the individual at CA2)
    |   :services            the Description of Services: the capstone/project title
    |
    | **Double asterisks** mark bold runs. Every part of every section is
    | numbered the way the template numbers its lists (1., 2., ... with a., b.
    | under them), so no two parts read as one run of text; an item may carry
    | its own lettered list. A section's lead-in line (IV-VI) stays unnumbered,
    | as in the template. `section` names the sections either side may add to
    | (App\Enums\MemorandumSection); `addition.placeholder` is the template's
    | "add more here" line, which the editor shows as a prompt and the printed
    | copy leaves out when nothing was added. Additions continue the section's
    | numbering. Section VII's additions are required: each is an Objective
    | (printed bold) followed by its Scope.
    |
    | The template prints IX's "Revisions and Modifications" paragraph twice,
    | word for word; the copy is kept once here.
    |
    | `revision` is the wording new agreements are written in, stored on each
    | one as agreements.moa_revision. A numbered item marked 'since' => N is
    | left out of agreements written in an earlier revision, so a signed copy
    | keeps the words it was signed against. Revision 2 (2026-11-28) added the
    | two Section IX terms on unresponsiveness and on changing CA1's Contract
    | Administrator.
    |
    */

    'sdpc_memorandum' => [
        'revision' => 2,
        'title' => 'MEMORANDUM OF AGREEMENT (MOA)',
        'footer' => 'SDPC MOA',

        'sections' => [
            [
                'numeral' => 'I',
                'heading' => 'PARTIES',
                'blocks' => [
                    ['numbered' => [
                        'The parties to this MOA are the CONTRACTING AGENCY, **:ca1**, hereafter referenced as "CA1" and the CUSTOMER AGENCY, **:ca2**, referenced as "CA2".',
                    ]],
                ],
            ],
            [
                'numeral' => 'II',
                'heading' => 'PURPOSE',
                'blocks' => [
                    ['numbered' => [
                        'The purpose of this Memorandum of Agreement (MOA) is to specifically identify the scope of services to be provided, establish the authorized individual or agency as the decision-maker or owner in the agreement, as well as the financial and human resources that are required for the provision of services. This MOA will also clearly identify the roles and responsibilities of each party as they relate to providing the consolidated services that serve both CA1 and CA2.',
                    ]],
                ],
            ],
            [
                'numeral' => 'III',
                'heading' => 'LINES OF AUTHORITY',
                'blocks' => [
                    ['numbered' => [
                        'CA1 and CA2 are legislatively established as separate agencies with distinct appropriations.',
                        'CA2 designates **:ca2_representative** as having the final authority on all policy or procedural matters pertaining to CA2.',
                        'The relationship between CA1 and CA2 as defined by this MOA is one of Contractor to customer.',
                        '**:ca1_representative** at CA1 and **:ca2_representative** at CA2 will be the Contract Administrators for this MOA.',
                    ]],
                ],
            ],
            [
                'numeral' => 'IV',
                'heading' => 'CUSTOMER AGENCY RESPONSIBILITIES',
                'section' => 'customer_agency',
                'new_page' => true,
                'blocks' => [
                    ['paragraph' => 'CUSTOMER AGENCY shall undertake the following activities during the duration of the MOA term:'],
                    ['numbered' => [
                        'Ensure adherence of CA2 to applicable federal and state laws and regulations and program guidelines.',
                        'Participate in training and meetings as requested by CA1.',
                        "Review and approve all documentation evidencing CA1's performance of services as set forth in the DESCRIPTION OF SERVICES and monitor CA1's compliance with the MOA.",
                        'Promptly reimburse allowable expenses according to the terms and conditions set forth in this MOA.',
                        'Be responsible for sharing results of security audits, internal audits or APA findings that pertain to the services set forth in this MOA and/or the supporting infrastructure with the CA1.',
                    ]],
                ],
                'addition' => ['placeholder' => 'Additional responsibilities should be included if required.', 'as' => 'numbered'],
            ],
            [
                'numeral' => 'V',
                'heading' => 'CONTRACTING AGENCY RESPONSIBILITIES',
                'section' => 'contracting_agency',
                'new_page' => true,
                'blocks' => [
                    ['paragraph' => 'CONTRACTING AGENCY shall undertake the following activities during the duration of the MOA term:'],
                    ['numbered' => [
                        'Offer training and meetings as necessary to meet the needs of CA2 in order to enhance effectiveness of **:services** provided per this MOA.',
                        'Be responsible for sharing results of security audits, internal audits or APA findings that pertain to the services as set forth in this MOA and/or the supporting infrastructure with the CA2.',
                    ]],
                ],
                'addition' => ['placeholder' => 'Additional responsibilities should be included if required.', 'as' => 'numbered'],
            ],
            [
                'numeral' => 'VI',
                'heading' => 'CONTRACTING AGENCY and CUSTOMER AGENCY RESPONSIBILITIES',
                'section' => 'joint',
                'new_page' => true,
                'blocks' => [
                    ['paragraph' => 'Both agencies shall jointly agree to undertake the following activities during the duration of the MOA term:'],
                    ['numbered' => [
                        'Work cooperatively to resolve any issues that arise during the course of administering this MOA.',
                        'Regularly monitor and evaluate the provision of services set forth by this MOA; and,',
                        'Modify and/or revise the scope of services as mutually agreed to in writing by both parties. Major updates or additional features beyond the agreed scope will not be accepted unless accompanied by a separate written agreement and additional payment.',
                    ]],
                ],
                'addition' => ['placeholder' => 'Additional responsibilities should be included if required.', 'as' => 'numbered'],
            ],
            [
                'numeral' => 'VII',
                'heading' => 'DESCRIPTION OF SERVICES',
                'section' => 'services',
                'new_page' => true,
                'blocks' => [],
                'addition' => [
                    'placeholder' => 'Enter specifics relative to the services covered by this MOA. They can follow this format:',
                    'example' => [
                        'CA1 has acquired an online tool/system to perform specific services that can be used by multiple agencies with the same or similar need. Use of this tool/system is shared between two or more agencies. Data will/will not be shared between the agencies.',
                        'CA1 offers the online tool/system as an accommodation to CA2 that has the express requirement. This tool/system is a shared online service to reduce the burden on customer agencies for duplicating purchases of the same tool/system or competing tools/systems and reduce the overall cost to the Commonwealth of Virginia.',
                    ],
                    'as' => 'services',
                ],
            ],
            [
                'numeral' => 'VIII',
                'heading' => 'COMPLIANCE TO REGULATIONS',
                'section' => 'compliance',
                'new_page' => true,
                'blocks' => [
                    ['numbered' => [
                        'In accordance with the Data Privacy Act of 2012 (Republic Act No. 10173) and the National Privacy Commission (NPC) Circular No. 16-03 on Personal Data Breach Management, if an employee from either agency, or subcontractor, or agent of either, knows or reasonably suspects that any personal data (personal information or sensitive personal information) obtained has been lost, stolen, or otherwise subject to unauthorized access, the discovering agency shall immediately notify the other through the appropriate Program Manager and their respective Data Protection Officer (DPO).',
                        [
                            'text' => 'Furthermore, the responsible agency must notify the National Privacy Commission (NPC) and the affected data subjects within seventy-two (72) hours upon knowledge of, or reasonable belief that, a personal data breach requiring notification has occurred. The notification must include the following information:',
                            'lettered' => [
                                'Cause(s) of the breach incident',
                                'Date(s) of the breach incident',
                                'Estimated size of the affected population (number of personal records)',
                                'The type of data exposed',
                                'Any mitigating factors',
                            ],
                        ],
                        'In the event of a security breach, CA1 and CA2 must comply with all notification actions and data protection protocols as required by Philippine law and NPC regulations. Any costs associated with the breach will be the responsibility of the agency that caused the breach.',
                    ]],
                ],
                'addition' => ['placeholder' => 'Enter additional regulations that may pertain to this MOA.', 'as' => 'numbered'],
            ],
            [
                'numeral' => 'IX',
                'heading' => 'TERMS OF AGREEMENT',
                'section' => 'terms',
                'new_page' => true,
                'blocks' => [
                    ['numbered' => [
                        '**Revisions and Modifications:** Minor revisions necessary for project completion are acceptable. Major updates or additional features beyond the agreed scope will not be accepted unless accompanied by a separate written agreement and additional payment.',
                        '**Termination:** Either party may request the termination of this Agreement for a valid reason, subject to proper notification and approval. Work completed up to termination shall be compensated accordingly.',
                        '**Duration (if applicable):** This Agreement takes effect on the specified date and remains valid until the Student/Team has successfully passed Capstone 2, unless terminated earlier by mutual consent.',
                        [
                            'since' => 2,
                            'text' => '**Termination Due to Unresponsiveness:** If CA2 (Client) fails to respond to project communications, milestone reviews, or scheduled meetings for fourteen (14) consecutive days, CA1 (Student Team) may issue a formal notice of inactivity through the SDPC platform. If CA2 fails to respond within five (5) days of said notice, this MOA shall be deemed terminated due to abandonment, releasing CA1 from further obligations under this agreement.',
                        ],
                        [
                            'since' => 2,
                            'text' => '**Change of Contract Administrator / Team Representative:** In the event that the designated Project Manager (Contract Administrator) of CA1 becomes inactive, withdraws from the academic course, or is unable to fulfill their duties, the remaining verified members of CA1 may nominate a replacement Project Manager from among themselves. Such transfer of authority shall take effect upon written digital confirmation by CA2 (Client), without invalidating the existing obligations and deliverables set forth in this MOA.',
                        ],
                    ]],
                ],
                'addition' => ['placeholder' => 'Describe the terms and conditions under which this agreement may be modified or terminated by the parties.', 'as' => 'numbered'],
            ],
            [
                'numeral' => 'X',
                'heading' => 'EFFECTIVE DATE AND SIGNATURE',
                'new_page' => true,
                'blocks' => [
                    ['numbered' => [
                        'This MOA shall be effective upon the signature of authorized officials of CA1 and CA2. It shall continue in perpetuity with yearly amendments as appropriate unless canceled in its entirety by either party in accordance with the applicable clauses contained herein. The terms will be reviewed annually. The MOA is automatically renewed unless written notice to modify the agreement is given by either party within 60 days of new fiscal year. The MOA can be terminated anytime by either party with written notice 60 days in advance of termination date.',
                    ]],
                ],
            ],
        ],

        /* Printed on each party's (Title) line under the signature block. */
        'signature_titles' => [
            'client' => 'Client Representative',
            'student' => 'Student Representative',
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Payment & Project Extension Addendum
    |--------------------------------------------------------------------------
    |
    | The wording of SDPC_Addendum.pdf (resources/documents/sdpc-addendum.pdf
    | is the blank form), drawn by components/agreements/addendum-document.tsx.
    | Nobody edits this text. The parties fill only Section II's services and
    | Section IV's target amount; the cover's names and title, the GCash
    | accounts, Section IV's table and the signature lines come from the
    | addendum itself (PresentAddendum).
    |
    | CA1 is the CONTRACTING AGENCY, the student team lead; CA2 the CUSTOMER
    | AGENCY, the client. That is this document's own legend (owner,
    | 2026-10-10), the reverse of the memorandum's.
    |
    | Blocks read like the memorandum's: a paragraph, or a numbered list whose
    | **double asterisks** print in bold.
    |
    */

    'sdpc_addendum' => [
        'title' => 'PAYMENT & PROJECT EXTENSION ADDENDUM (ADDENDUM)',
        'footer' => 'SDPC Addendum',

        'cover' => [
            'ca1' => 'CONTRACTING AGENCY / STUDENT TEAM LEAD NAME',
            'ca2' => 'CUSTOMER AGENCY / CLIENT NAME',
            'services' => 'DESCRIPTION OF EXTENDED SERVICES (Capstone / Project Extension Title)',
        ],

        'sections' => [
            [
                'numeral' => 'I',
                'heading' => 'PARTIES',
                'blocks' => [
                    ['paragraph' => 'The parties to this Addendum are the CONTRACTING AGENCY, hereafter referenced as "CA1" (representing the Student Developer Team) and the CUSTOMER AGENCY, hereafter referenced as "CA2" (representing the Client). This Addendum is entered into under the framework of the Student Developer Project Connection (SDPC) platform.'],
                ],
            ],
            [
                'numeral' => 'II',
                'heading' => 'PURPOSE & SCOPE OF EXTENSION',
                'key' => 'services',
                'blocks' => [
                    ['paragraph' => 'Pursuant to Section VI, Clause 3 and Section IX of the parent Memorandum of Agreement (MOA), the purpose of this Addendum is to formally extend the engagement duration, specify supplementary technical deliverables beyond the primary Capstone 2 academic scope, and establish an automated two-tier milestone payment process using the integrated PayMongo payment gateway.'],
                    ['paragraph' => 'CA1 agrees to perform the following extended post-capstone technical services for CA2:'],
                ],
                /* Shown while Section II is empty, on screen only: the PDF's own three items, as the format to follow. */
                'example' => [
                    '**Post-Deployment Maintenance**: Provide routine bug fixes, dependency updates, and environment stabilization.',
                    '**Feature Enhancements**: Implement supplementary client-requested modules as documented in the SDPC Project Management portal.',
                    '**Infrastructure Handover**: Configure production server hosting, domain records, and administrative credential transfers.',
                ],
            ],
            [
                'numeral' => 'III',
                'heading' => 'ELIGIBILITY & WORK COMMENCEMENT (80% THRESHOLD)',
                'blocks' => [
                    ['numbered' => [
                        '**Academic Protection Threshold:** In compliance with SDPC governance rules, project extension requests may only be activated once the original capstone deliverables have reached an evaluated completion metric of at least 80%. This condition guarantees that student academic commitments remain unimpaired prior to commercial commitments.',
                        '**Mobilization Prerequisite:** CA1 shall not be obligated or permitted to commence extended development work until Milestone 1 (Mobilization Downpayment) has been verified as cleared through the automated payment gateway.',
                    ]],
                ],
            ],
            [
                'numeral' => 'IV',
                'heading' => 'TWO-TIER MILESTONE PAYMENT TERMS (PAYMONGO GATEWAY)',
                'key' => 'payments',
                'new_page' => true,
                'blocks' => [
                    ['paragraph' => 'Settlement of financial considerations under this Addendum is strictly segmented into exactly two (2) milestones, denominated in Philippine Pesos (PHP), and settled via the integrated PayMongo payment gateway (supporting GCash):'],
                ],
                /* Section IV's table, one row per milestone and the total. */
                'milestones' => [
                    [
                        'name' => 'Milestone 1',
                        'description' => 'Mobilization Downpayment',
                        'condition' => 'Due immediately upon Addendum execution. Initiates development phase upon gateway clearance.',
                    ],
                    [
                        'name' => 'Milestone 2',
                        'description' => 'Full Payment (Final Balance)',
                        'condition' => 'Due upon completion of extended tasks and demonstration. Unlocks source code and repository access.',
                    ],
                    [
                        'name' => 'TOTAL',
                        'description' => 'Consolidated Extended Fee',
                        'condition' => 'Total agreed financial consideration for extended scope.',
                    ],
                ],
            ],
            [
                'numeral' => 'V',
                'heading' => 'AUTOMATED PAYMENT CLEARANCE & AUDIT LOGGING',
                'blocks' => [
                    ['numbered' => [
                        '**Elimination of Manual Submissions:** Neither physical receipt uploads nor manual 13-digit reference number entries are required from CA2. Payment authorization is executed directly through the PayMongo hosted checkout.',
                        '**Server-to-Server Webhooks:** Upon client authorization via GCash, PayMongo dispatches a secure webhook (checkout_session.payment.paid) directly to the SDPC backend, automatically transitioning the milestone status to Fully Paid without human delay.',
                        '**Transaction Audit Trail:** Every transaction automatically records a unique PayMongo Transaction ID (e.g., pay_xxxx) and an internal invoice identifier in the system database, ensuring an immutable financial audit trail.',
                    ]],
                ],
            ],
            [
                'numeral' => 'VI',
                'heading' => 'DIGITAL ASSET LOCK & INTELLECTUAL PROPERTY TRANSFER',
                'blocks' => [
                    ['numbered' => [
                        '**Software-Based Asset Lock:** In place of a custodial monetary escrow, the SDPC platform enforces a programmatic digital lock on all source code repositories, deployment archives, and production credentials.',
                        '**Asset Unlocking Condition:** Production files, unmasked repository links, and deployment configurations remain strictly inaccessible until Milestone 2 (Full Payment) achieves automated clearance through the gateway.',
                        '**Title and Ownership:** Final title and intellectual property ownership over the extended deliverables transfer to CA2 only upon complete settlement of Milestone 2, consistent with the parent MOA.',
                    ]],
                ],
            ],
            [
                'numeral' => 'VII',
                'heading' => 'COMPLIANCE TO REGULATIONS & DATA PRIVACY',
                'new_page' => true,
                'blocks' => [
                    ['numbered' => [
                        '**Data Privacy Act of 2012 (R.A. 10173):** In accordance with the Data Privacy Act of 2012 and National Privacy Commission regulations, all billing profiles, phone numbers, and transactional logs stored in SDPC are encrypted, masked on user interfaces, and isolated from public access.',
                        '**Non-Banking Entity Delimitation:** The SDPC platform functions solely as an academic software coordination tool and digital transaction ledger. The platform is not a financial institution, escrow depository, or licensed Operator of Payment Systems (OPS) under the Bangko Sentral ng Pilipinas (BSP). All monetary flows are cleared externally via BSP-licensed payment aggregators.',
                    ]],
                ],
            ],
            [
                'numeral' => 'VIII',
                'heading' => 'TERMS OF AGREEMENT & AMENDMENTS',
                'blocks' => [
                    ['numbered' => [
                        '**Revisions and Modifications:** Minor technical adjustments within the extended scope are permissible. Any major additions beyond the tasks herein require an additional written addendum and adjusted payment schedule.',
                        '**Termination:** Either party may terminate this Addendum with valid cause upon five (5) business days written notice through the SDPC messaging system. Uncompleted work shall be reconciled against milestone clearances.',
                        '**Duration:** This Addendum takes effect on the date of mutual electronic execution and remains active until final delivery of extended tasks or through the specified Extended Project End Date.',
                    ]],
                ],
            ],
            [
                'numeral' => 'IX',
                'heading' => 'EFFECTIVE DATE AND SIGNATURE',
                'blocks' => [
                    ['paragraph' => 'This Addendum shall be effective upon the mutual electronic signatures of authorized representatives of CA1 and CA2. Electronic signatures and timestamps generated through authenticated user accounts on the SDPC platform hold full legal validity under Republic Act No. 8792 (Electronic Commerce Act of 2000).'],
                ],
            ],
        ],

        /* The signature block's headings and (Title) lines. */
        'signatories' => [
            'student' => ['party' => 'CONTRACTING AGENCY (CA1)', 'title' => 'Student Team Lead'],
            'client' => ['party' => 'CUSTOMER AGENCY (CA2)', 'title' => 'Client Representative'],
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Memorandum of Agreement (earlier wording)
    |--------------------------------------------------------------------------
    |
    | The school's earlier Memorandum of Agreement, kept only for agreements
    | somebody signed under it (AgreementTemplate::Memorandum) — a signature
    | stays with the words it was given for. The blanks of the paper form are
    | filled from the agreement itself:
    |
    |   :project  the project title
    |   :starts   the date the client set for the work to start, or "the date
    |             both parties sign" while none is set
    |
    | **Double asterisks** mark the words the paper form prints in bold.
    |
    */

    'memorandum' => [
        'title' => 'Memorandum of Agreement',

        'purpose' => 'This Agreement establishes cooperation between the Client and the Student Developer Team for the project entitled ":project", setting clear responsibilities, scope, and terms.',

        'commitments' => [
            'The Student Developer Team agrees to design, develop, and deliver the project based on the approved scope.',
            'The Client agrees to provide necessary information, resources, and timely feedback.',
            'Major updates or additional features beyond the agreed scope will not be accepted unless accompanied by a separate written agreement and additional payment.',
        ],

        'sections' => [
            [
                'heading' => 'Client',
                'items' => [
                    'Provide clear requirements and supporting materials.',
                    'Review and approve deliverables promptly.',
                    'Discuss and agree on payment terms directly with the Student Developer Team.',
                ],
            ],
            [
                'heading' => 'Student Developer Team',
                'items' => [
                    'Deliver work according to the approved scope and timeline.',
                    'Provide regular updates and progress reports.',
                    'Maintain professionalism, confidentiality, and quality standards.',
                ],
            ],
            [
                'heading' => 'Revisions',
                'body' => 'Minor revisions necessary for project completion are acceptable. Major updates require additional payment.',
            ],
            [
                'heading' => 'Duration',
                'body' => 'This Agreement shall take effect on :starts and remain valid **until the Student/Team has successfully passed Capstone 2**, unless terminated earlier by mutual consent.',
            ],
            [
                'heading' => 'Termination',
                'body' => 'Either party may request the termination of this Agreement for a valid reason, subject to proper notification and approval. Work completed up to termination shall be compensated accordingly.',
            ],
            [
                'heading' => 'Confidentiality',
                'body' => 'Both parties agree to protect sensitive information shared during the project.',
            ],
        ],

        'closing' => 'This Agreement is effective upon signing and remains valid until project completion or mutual termination.',
    ],

    /*
    |--------------------------------------------------------------------------
    | Default Milestones
    |--------------------------------------------------------------------------
    |
    | The phases a new agreement starts with: Objective & Scope, then Turnover
    | (always the last). Section VII never adds a phase: when the agreement
    | starts, each service becomes one task in Objective & Scope, its
    | Objective the title and its Scope the description
    | (App\Actions\Agreements\SeedServiceTasks). Objective & Scope carries no
    | dates or deadlines; the timeline is Turnover's dates only, and Turnover
    | runs at least a month (owner, 2026-10-07). The amount is zero and the
    | dates blank until the client sets them, so nothing here asserts a price
    | or a deadline nobody agreed.
    |
    */

    'default_milestones' => ['Objective & Scope', 'Turnover'],

    /*
    |--------------------------------------------------------------------------
    | Default Terms
    |--------------------------------------------------------------------------
    |
    | The clauses agreements were written in before the Memorandum of
    | Agreement. Still stored on every new agreement, and still what an
    | agreement signed under them shows (AgreementTemplate::Clauses), but no
    | longer shown for — or edited on — a memorandum. Not legal advice.
    |
    */

    'default_terms' => [

        'intellectual_property' => 'All deliverables produced under this agreement transfer to the client on final payment, including source code, database schema and written documentation. The developer keeps a non-exclusive licence to present the work in an academic portfolio; no commercial resale or derivative distribution is permitted.',

        'confidentiality' => 'The developer treats all client-proprietary information as strictly confidential. Project data may be hosted on platform-approved repositories only, and access is revoked at turnover.',

        'academic' => 'The client agrees to provide a formal evaluation of the project on completion and permits the developer to present the project architecture and outcomes to their academic panel. The developer must ensure academic milestone deadlines are prioritised alongside project deliverables.',

    ],

];
