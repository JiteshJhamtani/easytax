<?php

return [
    'itr-filing' => [
        'employer_details' => ['label' => 'Employers, salary and Form 16 details', 'type' => 'textarea', 'required' => false, 'when_field' => 'has_salary', 'when_values' => ['yes']],
        'loss_details' => ['label' => 'Brokers, trading instruments and losses brought forward', 'type' => 'textarea', 'required' => false, 'conditions' => [['field' => 'has_capital_gains', 'values' => ['yes']], ['field' => 'has_business', 'values' => ['yes']]], 'match' => 'any'],
        'gains_breakdown' => ['label' => 'Capital gains by asset, purchase and sale dates, cost and proceeds', 'type' => 'textarea', 'required' => false, 'when_field' => 'has_capital_gains', 'when_values' => ['yes']],
        'business_breakdown' => ['label' => 'Business or trading income and expenses, including F&O', 'type' => 'textarea', 'required' => false, 'when_field' => 'has_business', 'when_values' => ['yes']],
        'deduction_details' => ['label' => 'Deductions, tax already paid and supporting references', 'type' => 'textarea', 'required' => false],
    ],
    'gst-registration' => [
        'signatory_details' => ['label' => 'Authorised signatory name, role and authority', 'type' => 'textarea', 'required' => false],
        'additional_sites' => ['label' => 'Any additional business premises?', 'type' => 'select', 'required' => false, 'options' => ['no' => 'No', 'yes' => 'Yes']],
        'site_addresses' => ['label' => 'Addresses, activities and occupancy for each additional site', 'type' => 'textarea', 'required' => true, 'when_field' => 'additional_sites', 'when_values' => ['yes']],
        'site_evidence' => ['label' => 'Additional premises and occupancy proofs', 'type' => 'file', 'required' => true, 'when_field' => 'additional_sites', 'when_values' => ['yes']],
    ],
    'gst-return-filing' => [
        'return_totals' => ['label' => 'Sales, purchases and input credit totals for reconciliation', 'type' => 'textarea', 'required' => false, 'when_field' => 'annual_turnover_range', 'when_values' => ['upto_35', 'above_35', 'with_turnover']],
    ],
    'gst-annual-package' => [
        'records_schedule' => ['label' => 'Who will provide invoices each period and when?', 'type' => 'textarea', 'required' => false],
    ],
    'section-8-company' => [
        'subscriber_roles' => ['label' => 'Subscriber roles and projected receipts and spending', 'type' => 'textarea', 'required' => false],
    ],
    'fpo-registration' => [
        'producer_office' => ['label' => 'Full registered office address and PIN', 'type' => 'textarea', 'required' => false],
        'producer_directors' => ['label' => 'Director names and roles', 'type' => 'textarea', 'required' => false],
    ],
    'ngo-trust-registration' => [
        'trust_property' => ['label' => 'Settlor, trust property and deed status', 'type' => 'textarea', 'required' => false, 'when_field' => 'registration_type', 'when_values' => ['trust']],
        'governing_roles' => ['label' => 'Governing body, member roles and bylaws', 'type' => 'textarea', 'required' => false, 'when_field' => 'registration_type', 'when_values' => ['society', 'ngo', 'school']],
    ],
    'private-limited-company-registration' => [
        'subscriber_allocation' => ['label' => 'Subscriber names, share allocation and director roles', 'type' => 'textarea', 'required' => false],
    ],
    'partnership-firm-registration' => [
        'partner_contributions' => ['label' => 'Capital contributed by each partner and deed terms', 'type' => 'textarea', 'required' => false],
    ],
    'msme-udyam-registration' => [
        'additional_units' => ['label' => 'Other units, addresses and activities', 'type' => 'textarea', 'required' => false],
    ],
    'trademark-registration' => [
        'goods_services' => ['label' => 'Goods or services covered by each trademark class', 'type' => 'textarea', 'required' => false],
    ],
    'opc-registration' => [
        'sole_member' => ['label' => 'Sole member name and relationship to the director', 'type' => 'text', 'required' => false],
        'nominee_consent' => ['label' => 'Has the nominee consented?', 'type' => 'select', 'required' => false, 'options' => ['no' => 'No', 'yes' => 'Yes']],
        'consent_proof' => ['label' => 'Nominee consent letter', 'type' => 'file', 'required' => false, 'when_field' => 'nominee_consent', 'when_values' => ['yes']],
    ],
    'llp-registration' => [
        'designated_roles' => ['label' => 'Designated partners, roles and individual contributions', 'type' => 'textarea', 'required' => false],
        'agreement_terms' => ['label' => 'LLP agreement status and sharing terms', 'type' => 'textarea', 'required' => false],
    ],
    'iec-application' => [
        'account_holder' => ['label' => 'Account holder as shown on bank proof', 'type' => 'text', 'required' => true],
        'account_number' => ['label' => 'Account number as shown on bank proof', 'type' => 'text', 'required' => true, 'validation' => 'string|min:5|max:30'],
    ],
    'brn-rajasthan' => [
        'acting_for_applicant' => ['label' => 'Is a representative applying on behalf of the applicant?', 'type' => 'select', 'required' => true, 'options' => ['no' => 'No', 'yes' => 'Yes']],
    ],
    'darpan-profile' => [
        'officer_checks' => ['label' => 'Officer names, roles and identity evidence references', 'type' => 'textarea', 'required' => true],
        'officer_proof' => ['label' => 'Authorised officer identity evidence', 'type' => 'file', 'required' => true],
    ],
    'food-licence' => [
        'site_profile' => ['label' => 'Site type, operating area and product categories', 'type' => 'textarea', 'required' => true],
        'product_evidence' => ['label' => 'Product and process specifications', 'type' => 'file', 'required' => true, 'when_field' => 'process', 'when_values' => ['yes']],
    ],
    'shop-act' => [
        'local_authority' => ['label' => 'Local authority and establishment type', 'type' => 'text', 'required' => true],
        'manager_name' => ['label' => 'Manager or responsible person', 'type' => 'text', 'required' => true],
    ],
    'startup-recognition' => [
        'business_activity' => ['label' => 'Main activity, product and business model', 'type' => 'textarea', 'required' => true],
    ],
    'design-protection' => [
        'class_numbers' => ['label' => 'Design class and subclass for each application', 'type' => 'text', 'required' => true],
        'designer' => ['label' => 'Designer and ownership relationship', 'type' => 'text', 'required' => true],
        'disclosure' => ['label' => 'Has the design been disclosed publicly?', 'type' => 'select', 'required' => true, 'options' => ['no' => 'No', 'yes' => 'Yes']],
        'disclosure_date' => ['label' => 'First public disclosure date', 'type' => 'date', 'required' => true, 'when_field' => 'disclosure', 'when_values' => ['yes']],
        'priority_country' => ['label' => 'Earlier filing country', 'type' => 'text', 'required' => true, 'when_field' => 'priority', 'when_values' => ['yes']],
        'priority_reference' => ['label' => 'Earlier application number', 'type' => 'text', 'required' => true, 'when_field' => 'priority', 'when_values' => ['yes']],
    ],
    'copyright-filing' => [
        'assigned' => ['label' => 'Were rights transferred?', 'type' => 'select', 'required' => true, 'options' => ['no' => 'No', 'yes' => 'Yes']],
        'assignment' => ['label' => 'Assignment agreement', 'type' => 'file', 'required' => true, 'when_field' => 'assigned', 'when_values' => ['yes']],
        'disputed' => ['label' => 'Is there an ownership dispute?', 'type' => 'select', 'required' => true, 'options' => ['no' => 'No', 'yes' => 'Yes']],
        'dispute_details' => ['label' => 'Dispute history and current position', 'type' => 'textarea', 'required' => true, 'when_field' => 'disputed', 'when_values' => ['yes']],
    ],
    'huf-setup' => [
        'huf_name' => ['label' => 'Exact HUF name', 'type' => 'text', 'required' => true],
        'formation_date' => ['label' => 'HUF formation date', 'type' => 'date', 'required' => true],
        'has_pan' => ['label' => 'Does the HUF already have a PAN?', 'type' => 'select', 'required' => true, 'options' => ['no' => 'No', 'yes' => 'Yes']],
        'pan_number' => ['label' => 'Existing HUF PAN', 'type' => 'text', 'required' => true, 'when_field' => 'has_pan', 'when_values' => ['yes']],
    ],
    'sole-proprietorship' => [
        'filings_requested' => ['label' => 'Registrations needed and existing identifiers', 'type' => 'textarea', 'required' => true, 'when_field' => 'work', 'when_values' => ['filings', 'annual']],
        'account_number' => ['label' => 'Business bank account number', 'type' => 'text', 'required' => true, 'when_field' => 'work', 'when_values' => ['filings'], 'validation' => 'string|min:5|max:30'],
        'ifsc_code' => ['label' => 'Bank IFSC', 'type' => 'text', 'required' => true, 'when_field' => 'work', 'when_values' => ['filings']],
        'bank_evidence' => ['label' => 'Business bank evidence', 'type' => 'file', 'required' => true, 'when_field' => 'work', 'when_values' => ['filings']],
    ],
    'ngo-tax-approvals' => [
        'prior_approval' => ['label' => 'Any previous approval or registration order?', 'type' => 'select', 'required' => true, 'options' => ['no' => 'No', 'yes' => 'Yes']],
        'order_dates' => ['label' => 'Order references, dates and validity', 'type' => 'textarea', 'required' => true, 'when_field' => 'prior_approval', 'when_values' => ['yes']],
        'amendments' => ['label' => 'Changes to objects or governing terms, if any', 'type' => 'textarea', 'required' => false],
    ],
    'csr-support' => [
        'signatory' => ['label' => 'Signatory name and designation', 'type' => 'text', 'required' => true],
        'approval_ids' => ['label' => 'Current approvals, identifiers and validity, or none', 'type' => 'textarea', 'required' => true],
    ],
    'xbrl-filing' => [
        'group_entities' => ['label' => 'Group entities and consolidation scope', 'type' => 'textarea', 'required' => true, 'when_field' => 'framework', 'when_values' => ['consolidated', 'indas']],
    ],
    'roc-compliance' => [
        'signatory' => ['label' => 'Filing signatory name and identifier', 'type' => 'text', 'required' => true, 'when_field' => 'work', 'when_values' => ['event', 'annual']],
        'resolution_reference' => ['label' => 'Resolution date and reference', 'type' => 'text', 'required' => true, 'when_field' => 'work', 'when_values' => ['event']],
    ],
    'gst-consultation' => [
        'transaction_type' => ['label' => 'Transaction type and parties involved', 'type' => 'text', 'required' => true],
        'written_brief' => ['label' => 'Facts and supporting evidence for the written response', 'type' => 'file', 'required' => true, 'when_field' => 'work', 'when_values' => ['reply']],
    ],
    'tax-planning' => [
        'income_breakdown' => ['label' => 'Amounts by source and taxpayer, including family members where relevant', 'type' => 'textarea', 'required' => true],
    ],
    'tds-statements' => [
        'statement_form' => ['label' => 'Resident statement form', 'type' => 'select', 'required' => true, 'when_field' => 'statement', 'when_values' => ['resident'], 'options' => ['24q' => 'Salary payments (24Q)', '26q' => 'Other resident payments (26Q)']],
        'deduction_total' => ['label' => 'Total tax deducted in rupees', 'type' => 'text', 'required' => true, 'validation' => 'numeric|min:0|max:999999999999'],
        'challan_total' => ['label' => 'Total allocated to challans in rupees', 'type' => 'text', 'required' => true, 'validation' => 'numeric|min:0|max:999999999999'],
        'allocation_note' => ['label' => 'Explain any difference between deductions and challan allocations', 'type' => 'textarea', 'required' => false],
        'deduction_detail' => ['label' => 'Register must include each payee’s name, PAN or reason unavailable, section, payment date, gross amount, tax and challan reference', 'type' => 'select', 'required' => true, 'options' => ['checked' => 'Register checked']],
    ],
    'nri-advisory' => [
        'transaction_date' => ['label' => 'Date of transaction or proposed transfer', 'type' => 'date', 'required' => true, 'when_field' => 'work', 'when_values' => ['treaty', 'remit']],
        'treaty_question' => ['label' => 'Treaty, capital gains or property question', 'type' => 'textarea', 'required' => true, 'when_field' => 'work', 'when_values' => ['treaty']],
    ],
    'nri-return' => [
        'pan_number' => ['label' => 'Taxpayer PAN', 'type' => 'text', 'required' => true],
        'refund_account' => ['label' => 'Refund account for this return', 'type' => 'select', 'required' => true, 'options' => ['indian' => 'Indian account', 'foreign' => 'Overseas account', 'none' => 'No refund expected']],
        'account_number' => ['label' => 'Refund bank account number', 'type' => 'text', 'required' => true, 'validation' => 'string|min:5|max:30', 'when_field' => 'refund_account', 'when_values' => ['indian']],
        'ifsc_code' => ['label' => 'Bank IFSC', 'type' => 'text', 'required' => true, 'when_field' => 'refund_account', 'when_values' => ['indian']],
        'foreign_bank' => ['label' => 'Bank, country, account identifier and SWIFT code', 'type' => 'textarea', 'required' => true, 'when_field' => 'refund_account', 'when_values' => ['foreign']],
        'income_amounts' => ['label' => 'Amounts by income source and taxes paid', 'type' => 'textarea', 'required' => true],
        'property_values' => ['label' => 'Asset, dates, cost, proceeds and expenses', 'type' => 'textarea', 'required' => true, 'when_field' => 'work', 'when_values' => ['gains', 'transaction']],
        'treaty_details' => ['label' => 'Treaty country, relief and tax paid abroad', 'type' => 'textarea', 'required' => true, 'when_field' => 'claim', 'when_values' => ['yes']],
        'bank_proof' => ['label' => 'Refund account evidence', 'type' => 'file', 'required' => true, 'when_field' => 'refund_account', 'when_values' => ['indian', 'foreign']],
    ],
    'iso-readiness' => [
        'certification_history' => ['label' => 'Previous certificates, audit findings and target markets', 'type' => 'textarea', 'required' => true],
    ],
    'rera-registration' => [
        'regulator' => ['label' => 'State authority and any existing RERA number', 'type' => 'text', 'required' => true],
    ],
    'patent-assistance' => [
        'invention_title' => ['label' => 'Invention title and general technical field only', 'type' => 'text', 'required' => true],
        'filing_history' => ['label' => 'Prior applications, countries and deadlines, if any', 'type' => 'textarea', 'required' => false],
    ],
    'foreign-company' => [
        'investment_plan' => ['label' => 'Investment amount, ownership percentages and activity sector', 'type' => 'textarea', 'required' => true],
    ],
    'fcra-support' => [
        'funding_sources' => ['label' => 'Contribution sources, currency, amounts and intended use', 'type' => 'textarea', 'required' => true],
    ],
    'section-8-closure' => [
        'closure_plan' => ['label' => 'Reason for closure and proposed asset disposal', 'type' => 'textarea', 'required' => true],
    ],
    'legal-secretarial' => [
        'background' => ['label' => 'Relevant facts, dates, risks and previous advice', 'type' => 'textarea', 'required' => true],
    ],
    'ngo-audit' => [
        'grant_conditions' => ['label' => 'Funding restrictions, reporting format and deadline', 'type' => 'textarea', 'required' => true],
    ],
    'bank-audit' => [
        'access_limits' => ['label' => 'Authorised audit scope and access restrictions', 'type' => 'textarea', 'required' => true],
    ],
    'tax-audit' => [
        'pan_number' => ['label' => 'Taxpayer PAN', 'type' => 'text', 'required' => true],
        'tax_profile' => ['label' => 'Accounting method, tax regime and prior audit observations', 'type' => 'textarea', 'required' => true],
    ],
    'gst-audit' => [
        'gstin_list' => ['label' => 'GSTIN and filing history for each state', 'type' => 'textarea', 'required' => true],
    ],
    'statutory-audit' => [
        'reporting_basis' => ['label' => 'Accounting framework, reporting entities and deadline', 'type' => 'textarea', 'required' => true],
    ],
    'stock-audit' => [
        'stock_controls' => ['label' => 'Stock value, cut-off instructions and site contacts', 'type' => 'textarea', 'required' => true],
    ],
    'project-financing' => [
        'repayment_plan' => ['label' => 'Projected cash flow, repayment plan and existing debt', 'type' => 'textarea', 'required' => true],
    ],
    'notice-assistance' => [
        'pan_number' => ['label' => 'Taxpayer PAN', 'type' => 'text', 'required' => true],
        'issue_summary' => ['label' => 'Disputed items, amounts and response requested', 'type' => 'textarea', 'required' => true],
    ],
    'updated-return' => [
        'pan_number' => ['label' => 'Taxpayer PAN', 'type' => 'text', 'required' => true],
        'changes_by_year' => ['label' => 'Year-wise income changes, taxes paid and pending proceedings', 'type' => 'textarea', 'required' => true],
    ],
];
