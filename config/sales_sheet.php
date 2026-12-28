<?php

return [
    /*
     * The salesmen's commission: this percentage of the money each collected,
     * after taking out the VAT included in it: recovery x 100 / 115.
     * 'percent_until' has the percentages of earlier months.
     */
    'commission' => [
        'percent' => 3,
        // By the last month (Y-m) it held for, earliest first.
        'percent_until' => ['2026-06' => 2],
        // What the salesmen are paid, and see on their own dashboard.
        'salesman_percent' => 1,
        'vat_percent' => 15,
    ],

    /*
     * The items of the salesmen's monthly quantity sheet, in its order: what
     * the sheet calls each one, and its name in Tally. An item renamed in Tally
     * since is found by its earlier name too.
     */
    'items' => [
        'ABU REHAM 40KG' => 'RICE ABU ( REHAM ) BASMATI 40kg',
        'ABU REHAM 10KG' => 'ABU REHAM BASMATI 10 KG * 4 PCS',
        'ABU REHAM 05KG' => 'ABU REHAM BASMATI 5 KG * 8 PCS',
        'REHAM 40KG' => 'RICE REHAM SELLA ( INDIA ) 40 KG',
        'REHAM 10KG' => 'RICE REHAM INDIA ( 10 KG X 4 PCS )',
        'REHAM 05KG' => 'RICE REHAM INDIA ( 5 KG x 8 Pc )',
        'LAHORI BIRYANI 40KG' => 'RICE LAHORI BIRYANI 40 KG',
        'LAHORI BIRYANI 10KG' => 'RICE LAHORI BIRYANI 4 pc X 10 kg',
        'LAHORI BIRYANI 05KG' => 'RICE LAHORI BIRYANI 8 Pc X 5 Kg',
        'PAMEER INDIA 40KG' => 'RICE PAMEER ( INDIA ) 40KG',
        'PAMEER PAK 40KG' => 'RICE PAMEER 1121 PAKISTAN 40KG',
        'CLASSIC GOLDEN 40KG' => 'RICE CLASSIC GOLDEN 1121 INDIA 40 KG',
        'ANJUM INDIA 40KG' => 'RICE ANJUM ( INDIA ) 40 KG',
        'ANJUM INDIA 05KG' => 'RICE ANJUM ( INDIA ) 8 Pc X 5Kg',
        'SONA MUMTAZ 40KG' => 'INDIAN RICE SONA MUMTAZ 40 KG',
        'PUNJABI PAKISTAN 40KG' => 'PAKISTANI PUNJABI RICE 40 KG',
        'PUNJABI PAKISTAN 10KG' => 'PAKISTANI PUNJABI RICE ( 10 KG X 4 PCS )',
        'PUNJABI INDIAN 40KG' => 'INDIAN RICE PUNJABI AL REHAM 40 KG',
        'PUNJABI INDIAN 10KG' => 'INDIAN PUNJABI RICE ( 10 KG X 4 PCS )',
        'PUNJABI 01KG' => 'RICE PUNJABI REHAM ( 1KG x 20 Pcs )',
        'DHAKA SELLA 40KG' => 'RICE DHAKA SELLA BASMATI 40 KG',
        'DHAKA SELLA 10KG' => 'RICE DHAKA SELA BASMATI (10KG X 4PCS)',
        'DHAKA BIRYANI 40KG' => 'DHAKA BIRYANI RICE STEAM 40 KG',
        'SAMEER SELLA 10KG' => 'RICE SAMEER SELA ( INDIA ) 4 x 10kg',
        'JEERAKASALA 20KG' => 'REHAM ( JEERAKASALA RICE ) 20 KG',
        'SHAWAYA 40KG' => 'RICE SHAWAYA CREAMY 1121 40 KG',
        'SIYAM PAK 40KG' => 'RICE SIYAM PAK 40KG',
        'BROKEN RICE 40KG' => 'RICE BROKEN PAKISTAN 40 KG',
        'MORY 500GM X 10PC' => 'MORY 500 GM X 10 PC',
        'MORY 250GM X 20PC' => 'MORY 250 GM x 20pc /CTN',
        'RICE POWDER 40KG' => 'RICE POWDER 40 KG',
        'DEARA CHICKPEAS (12)' => 'NO ( 12 ) *DEARA* CHICK PEAS 15KG',
        'MEXICO CHICK PEAS (11)' => 'NO 11 CHICK PEAS MEXICO 15 KG',
        'MEXICO CHICK PEAS (12)' => '( MEXICO ) NO 12 CHICK PEAS 15 KG',
        'RUSSIAN CHICKPEAS (7)' => 'NO ( 7 ) RUSSIAN CHICK PEAS 15 KG',
        'BLACK CHANA 15KG (Reham)' => 'BLACK CHANA ( REHAM ) 15 KG',
        'GUDAMA (ROASTED GRAM WITHOUT SHELL)' => 'Gudama 10 Kg',
        'KASURI METHI' => 'REHAM KASURI METHI 50 GM * 48 PC',
        'SAAG' => 'SAAG ( REHAM ) 400gm X 12p',
        'VERMICELLI' => 'REHAM VERMICILLIES 48 X 150 Gm',
        'FRIED ONION 4.5KG PAK' => 'PAKISTANI ONION ( FRIED ) 4.5k X 2 Pc',
        'FRIED ONION 4.5KG IND' => 'INDIAN ONION FRIED 4.5 X 2 PCS',
        'FRIED ONION 400GM X 24' => 'FRIED ONION PAK ( 400gm* 24 Pcs)',
        'REHAM MONOSODIUM 400GM X 20' => 'REHAM MONOSODIUM 400G X 20',
        'PINK SALT 1KG X 12PC' => 'REHAM PINK SALT 1 KG X 12 PCS',
        'GUR INDIA 10KG' => 'NEW ( DESI GUR ) IND 10 KG',
        'GUR PAKISTAN 10KG' => 'GUR PAKISTANI 10 KG',
        'TOMATO PASTE 4.5KG' => 'BIG REHAM TOMATO PASTE 4.5 Kg x 3 Pcs',
        'MANGO PICKLE 400GM' => 'REHAM PICKLE MANGO (400g X 12)',
        'MIX PICKLE 1KG' => 'REHAM PICKLE MIXED (1Kg X 6 )',
        'MUSTARD OIL 1L X 12PCS' => 'REHAM MUSTARD OIL ( 1L X 12 PCS)',
        'MUSTARD OIL 400ML X 24PCS' => 'REHAM MUSTARD OIL ( 400 ML X 24 PCS )',
        'MUSTARD OIL 200ML X 24PCS' => 'REHAM MUSTARD OIL ( 200 ML X 24 PCS )',
        'CARBONA 25KG' => 'CARBONA CHINA ( REHAM ) 25 KG',
        'FENNEL SEED 10KG' => 'Fennel Seed (REHAM) 10Kg',
        'SESAME SEED 1KG X 10' => 'INDIA SEASAME SEED 1 KG X 10 KG',
        'SESAME SEED PAK 10KG' => 'SEASAME SEED ( PAK ) 10 KG',
        'CRUSH CHILI PLASTIC BAG 10KG' => 'CRUSH CHILLI ( PLASTIC) 10 KG',
        'CRUSH CHILI PAK 10KG' => 'CHILLI CRUSH PAKISTAN CARTOON 10 KG',
        'CHILI POWDER SONA 1KG X 10' => 'SONA CHILLI POWDER ( 1 KG x 10 )',
        'CHILI POWDER SONA 10KG' => 'SONA CHLLI POWDER 10kg',
        'CHILI POWDER LAHORI 10KG' => 'CHILLI POWDER ( LAHORI ) 10 KG',
        'CHILI POWDER LAHORI 15KG' => 'CHILLI POWDER LAHORI 15 KG',
        'CHILI POWDER REHAM 15KG' => 'CHILLI POWDER ( REHAM ) 15 KG',
        'ORIGINAL CHILLI REHAM 15KG' => 'ORIGINAL REHAM CHILLI#1 15 KG',
        'TIGER CHILLI POWDER 15KG' => 'TIGER CHILLI POWDER 15 KG',
        'COCONUT POWDER SRILANKA 7KG' => 'COCONUT PWD ( SRILANKA ) 7 KG',
        'COCONUT POWDER VIETNAM 7KG' => 'COCONUT PWD ( VIETNAM ) 7 KG',
        'COCONUT POWDER INDONESIA 7KG' => 'COCONUT PWD ( INDONESIA ) 7 KG',
    ],
];
