<?php

$shopRates = [
    'small' => ['0–10 employees', 5000], 'medium' => ['11–50 employees', 20000],
    'large' => ['51–100 employees', 50000], 'largest' => ['101 or more employees', 150000],
];
$shopSource = 'https://rajnivesh.rajasthan.gov.in/Home/DepartmentWiseFee';
$employees = ['label' => 'Employees at the establishment', 'type' => 'number', 'minimum' => 0];
$mcaRates = [
    'low' => ['No capital or below ₹1 lakh', 200], 'one' => ['₹1 lakh to under ₹5 lakh', 300],
    'five' => ['₹5 lakh to under ₹25 lakh', 400], 'quarter' => ['₹25 lakh to under ₹1 crore', 500],
    'crore' => ['₹1 crore or more', 600],
];
$mcaSource = 'https://www.mca.gov.in/content/dam/mca/mca-forms-instruction-kit/Instruction%20Kit_AOC-4.pdf#page=24';
$capital = ['label' => 'Nominal share capital in rupees (zero if none)', 'type' => 'number', 'minimum' => 0];

return [
    'iec-application' => [
        'rates' => ['new' => ['New IEC application', 500]],
        'source' => 'https://content.dgft.gov.in/Website/dgftprod/85f0e5a2-14d7-4e66-b9c4-4eba7bfd1810/Appendix-2k.pdf',
    ],
    'design-protection' => [
        'fields' => [
            'applicant' => ['label' => 'Design applicant category', 'options' => [
                'eligible' => 'Individual, eligible startup or small entity only', 'other' => 'Other applicant or mixed group', 'unknown' => 'Unsure']],
            'class_count' => ['label' => 'Number of design applications (one per class for this design)', 'type' => 'number', 'minimum' => 1],
        ],
        'rates' => ['eligible' => ['Individual, startup or small entity per application', 1000], 'other' => ['Other applicant per application', 4000]],
        'source' => 'https://www.ipindia.gov.in/storage/manual-content/ccf994c4-8cf6-4262-8781-135f31dcdc6f.pdf',
    ],
    'copyright-filing' => [
        'fields' => ['category' => ['label' => 'Copyright scope for one work', 'options' => [
            'ordinary' => 'One literary, artistic, dramatic or musical work without commercial use',
            'software' => 'One computer program without goods or services use',
            'commercial' => 'One literary or artistic work used for goods or services',
            'support' => 'Hearing or assignment advice only, no new filing',
            'other' => 'Other work, multiple works or separate filing',
        ]]],
        'rates' => ['ordinary' => ['Standard registration per work', 500], 'commercial' => ['Literary or artistic work used for goods or services', 2000]],
        'source' => 'https://copyright.gov.in/Documents/Copyright_Rules_2013_and_Forms.pdf#page=76',
    ],
    'food-licence' => [
        'fields' => ['food_category' => ['label' => 'FoSCoS activity for the first annual fee', 'options' => [
            'service' => 'Ordinary restaurant, caterer or retail shop',
            'small' => 'Manufacturer below 1 tonne per day, excluding milk and milling',
            'large' => 'Manufacturer above 1 tonne per day, excluding milk and milling',
            'other' => 'Other activity, exemption or uncertain classification',
        ]]],
        'rates' => ['registration' => ['State registration', 100], 'service' => ['State food service or retail', 2000],
            'small' => ['State manufacturer below 1 tonne', 3000], 'large' => ['State manufacturer above 1 tonne', 5000],
            'central' => ['Central licence', 7500], 'central_tax' => ['Central licence portal GST', 1350]],
        'source' => 'https://fssai.gov.in/docs/food-law/regulations/Comp_Licensing_Registration_Version_III_04_12_2026.pdf#page=31',
    ],
    'shop-act' => [
        'fields' => ['employee_count' => $employees, 'shop_timing' => ['label' => 'Registration scope', 'options' => [
            'regular' => 'New on-time Rajasthan registration at standard rates', 'advice' => 'Labour advice only, no filing', 'other' => 'Late, exempt, renewal or uncertain']]],
        'rates' => $shopRates, 'source' => $shopSource,
    ],
    'sole-proprietorship' => [
        'fields' => [
            'shop_scope' => ['label' => 'Establishment registration', 'options' => ['none' => 'Guidance only', 'regular' => 'New on-time Rajasthan shop registration', 'other' => 'Other state or special case']],
            'employee_count' => $employees + ['when_field' => 'shop_scope', 'when_values' => ['regular']],
        ],
        'rates' => $shopRates, 'source' => $shopSource,
    ],
    'huf-setup' => [
        'fields' => ['has_pan' => ['label' => 'Does the HUF already have a PAN?', 'options' => ['no' => 'No', 'yes' => 'Yes']], 'pan_mode' => ['label' => 'PAN delivery via Protean centre', 'options' => [
            'deed' => 'Deed drafting only, no PAN application', 'paper' => 'Physical PAN delivered in India', 'digital' => 'Email only', 'other' => 'Other mode or stamp duty assistance']]],
        'rates' => ['paper' => ['Physical PAN in India, tax included', 107], 'digital' => ['Electronic PAN, tax included', 72]],
        'source' => 'https://tinpan.proteantech.in/services/pan/pan-introduction',
    ],
    'xbrl-filing' => [
        'fields' => ['capital' => $capital, 'status' => ['label' => 'MCA submission', 'options' => [
            'current' => 'One on-time AOC-4 XBRL filing for one Indian company', 'other' => 'Late, multiple or special filings']]],
        'rates' => $mcaRates, 'source' => $mcaSource,
    ],
    'roc-compliance' => [
        'fields' => ['capital' => $capital, 'entity' => ['label' => 'Entity and filings included', 'options' => [
            'single' => 'Indian company, one regular AOC-4 or MGT-7 filing',
            'pair' => 'Indian company, one AOC-4 and one MGT-7',
            'advice' => 'Ongoing secretarial advice without statutory filing',
            'other' => 'LLP, other event, additional filings or special rates']]],
        'rates' => $mcaRates, 'source' => $mcaSource,
    ],
];
