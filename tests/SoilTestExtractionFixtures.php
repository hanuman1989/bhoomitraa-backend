<?php

/*
 * Synthetic OCR text for SoilTestExtractor tests. Names, numbers and places are invented; they are
 * not real farmers, laboratories or agricultural values.
 */

/** A Rajasthan Soil Health Card in Hindi, with Devanagari digits, personal details and a recommendation area. */
function soilTestHindiCardText(): string
{
    return <<<'TEXT'
    राजस्थान सरकार
    मृदा स्वास्थ्य कार्ड
    मृदा स्वास्थ्य कार्ड संख्या : RJ/JPR/2026/0457
    किसान का नाम : रामलाल
    पिता का नाम : मोहनलाल
    मोबाइल : 9876543210
    आधार संख्या : 1234 5678 9012
    खसरा संख्या : 245/2
    ग्राम : कालवाड़
    अक्षांश : 26.9124 देशांतर : 75.7873
    प्रयोगशाला का नाम : मृदा परीक्षण प्रयोगशाला, दुर्गापुरा, जयपुर
    परीक्षण की तिथि : १५ नवंबर २०२६
    क्र.सं. पैरामीटर परीक्षण मान इकाई दर-निर्धारण
    १ पीएच (1:2.5) ८.२ - क्षारीय
    २ विद्युत चालकता (ई.सी.) ०.४५ dS/m सामान्य
    ३ जैविक कार्बन ०.३२ %% निम्न
    ४ उपलब्ध नाइट्रोजन १८५ किग्रा/हेक्टेयर निम्न
    ५ उपलब्ध फास्फोरस (P₂O₅) ३५.०० kg/ha मध्यम
    ६ उपलब्ध पोटाश (K2O) २९० kg/ha मध्यम
    ७ गंधक उपलब्ध नहीं है
    ८ जस्ता ०.५२ ppm पर्याप्त
    ९ लोहा 4.8 ppm
    १० तांबा 0.9 ppm
    ११ मैंगनीज 6.1 ppm
    १२ बोरॉन -
    उर्वरक संस्तुति
    नाइट्रोजन 120 किग्रा/हेक्टेयर यूरिया
    फास्फोरस 60 kg/ha DAP 87 kg/ha
    TEXT;
}

/** A private laboratory report in English, with ratings, reference ranges, a range value and an unknown unit. */
function soilTestEnglishReportText(): string
{
    return <<<'TEXT'
    GreenLeaf Agri Testing Laboratory
    Report No: GL-2026-1189
    Date of Testing: 02/12/2026
    Farmer Name: Suresh Kumar
    Phone: +91 98290 12345
    Address: Plot 12, Main Road
    Survey No: 112/3
    GPS: 26.91, 75.78
    Parameter Result Unit Rating Normal Range
    Soil pH (1:2) 7.6 Neutral 6.5-7.5
    Electrical Conductivity (EC) 0.38 dS/m Normal <1.0
    Organic Carbon (OC) 0.61 % Medium 0.5-0.75
    Available Nitrogen (N) 245 kg/ha Low 280-560
    Available Phosphorus (P) 18.5 kg/ha Medium Olsen method
    Available Potassium (K) 210 mg/l Medium
    Sulphur (S) 10 - 25 ppm
    Zinc (Zn) 0.48 ppm
    Iron (Fe) NA
    Copper (Cu) 0.62 ppm
    Manganese (Mn) 3.2 ppm
    Boron (B) BDL
    Recommendations
    Apply Urea 100 kg/ha and Zinc 25 kg/ha
    TEXT;
}

/** A mixed Hindi and English report: a conflict, an out-of-limit value, a unit not allowed and a future date. */
function soilTestMixedReportText(): string
{
    return <<<'TEXT'
    Soil Health Card / मृदा स्वास्थ्य कार्ड
    Test Date / परीक्षण की तिथि: 25 Dec 2026
    pH / पीएच 6.9
    pH 7.2
    N / नाइट्रोजन 260 kg/ha
    जैविक कार्बन 120 %
    जस्ता 0.6 kg/ha
    Available Phosphorus P2O5 22 kg/ha
    TEXT;
}

/** A blurred photo read: numbers without units next to their names, as on a crumpled multi-card Soil Health Card. */
function soilTestUnitlessCardText(): string
{
    return <<<'TEXT'
    मृदा स्वास्थ्य कार्ड
    पीएच 8.40
    जैविक कार्बन 08
    फास्फोरस 0
    पोटाश 0
    सल्फर 68
    जिंक 775
    आयरन 5.00 ppm
    कॉपर 070
    TEXT;
}

/** A partly clear read: pH, two values with units and two without. */
function soilTestPartlyUnitlessText(): string
{
    return <<<'TEXT'
    Soil Health Card
    pH 7.8
    Available Nitrogen 210 kg/ha
    Organic Carbon 0.45 %
    Zinc 0.64
    Copper 0.60
    TEXT;
}
