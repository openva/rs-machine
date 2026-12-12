<?php

/*
 * Instantiate the logging class
 */
$log = new Log();

/*
 * Get a list of some bills that lack tags
 */
$sql = 'SELECT bills.id, bills.number, bills.catch_line, bills.summary
        FROM bills
        LEFT JOIN tags
        ON bills.id=tags.bill_id
        WHERE
            session_id = ' . SESSION_ID . ' AND
            tags.bill_id IS NULL AND
            summary IS NOT NULL
        ORDER BY
            bills.date_introduced DESC
        LIMIT 10';
$stmt = $GLOBALS['dbh']->prepare($sql);
$stmt->execute();
$bills = $stmt->fetchAll(PDO::FETCH_ASSOC);

if (count($bills) == 0) {
    return;
}

foreach ($bills as &$bill) {
    $bill['summary'] = strip_tags($bill['summary']);
}
unset($bill);

// Don't ask OpenAI while its spend limit is reached.
$quota = \RsMachine\OpenAiQuota::shared();
if ($quota->pausedUntil() !== null) {
    return $quota->skipped();
}

/*
 * Submit each bill to OpenAI
 */
$api_key = OPENAI_KEY;
$endpoint = 'https://api.openai.com/v1/chat/completions';

$role = <<<ROLE
You are a helpful assistant who generates tags to describe legislation. Given the title and
description of a bill, you generate 1–6 tags that capture the purpose and impact of a bill. Each
tag is 1–2 words long, and use simple English. For example, a bill about the regulation of
automatic firearms might be tagged include "guns" and "weapon." A bill about the availability of
birth control might be tagged "abortion," "reproductive rights," and "medicine." For reference,
these are some of the most common tags in the system now:

```
commendation, education, transportation, tax, locality, business, court, crime, regulation, school,
health, election, voting, real estate, children, safety, police, environment, vehicle, permission,
property, insurance, dillon rule, energy, gun, license, firearm, study, mental health, medicine,
privacy, alcohol, college, scc, constitution, sbe, highway, income tax, tax credit, foia,
employment, health insurance, disability, school board, constitutional amendment, water, elections,
redistricting, weapon, immigration, electricity, university, student, governor, social services,
utility, military, healthcare, internet, abc, drugs, gun safety, dmv, animal, employee, prison,
government, transparency, dss, sales tax, ethics, retirement, property tax, campaign finance, sex,
judge, budget, doctor, technology, gun control, finance, abortion, pollution, driving, legislature,
felony, handgun, sex offender, sunlight, license plate, housing, board, absentee voting, fee,
procurement, board of education, veteran, voting, elections, elderly
```

Provide ONLY tags in response to the query, separated by commas, in lowercase.
ROLE;

/*
 * Create an initial connection to the endpoint, to be reused on each loop
 */
$ch = curl_init($endpoint);
curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
curl_setopt($ch, CURLOPT_POST, true);
curl_setopt($ch, CURLOPT_HTTPHEADER, [
    'Content-Type: application/json',
    'Authorization: Bearer ' . $api_key
]);

foreach ($bills as $bill) {
    $prompt = $bill['catch_line'] . "\n\n" . $bill['summary'];

    /*
     * A reasoning model, which OpenAI named to replace gpt-5-mini (shut down December 11, 2026). Its
     * reasoning is billed as output, and tagging needs none. (It doesn't accept "minimal".)
     */
    $data = [
        'model' => 'gpt-6.1-terra',
        'reasoning_effort' => 'none',
        'messages' => [
            ['role' => 'system', 'content' => $role],
            ['role' => 'user', 'content' => 'Please provide tags for the following bill: ' . $prompt]
        ]
    ];

    /*
     * Submit query
     */
    curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($data));
    $response = curl_exec($ch);
    if (curl_errno($ch)) {
        echo 'cURL error: ' . curl_error($ch);
        $log->put('ERROR: Could not query OpenAI API, with this failure: ' . curl_error($ch), 3);
    }

    /*
     * Use the response
     */
    $result = json_decode((string) $response, true);
    if (\RsMachine\OpenAiQuota::isExhausted($result)) {
        $quota->recordExhausted($log, 'tags', $result);
        return $quota->skipped();
    }
    if (!isset($result['choices'][0]['message']['content'])) {
        if (isset($result['error'])) {
            $log->put('OpenAI returned an error for ' . $bill['number'] . ' tags: '
                . ($result['error']['message'] ?? 'Unknown error'), 5);
        } else {
            $log->put('OpenAI failed to return tags for ' . $bill['number'] . '.', 5);
        }
    } else {
        $quota->clear();
        $generated_text = strtolower($result['choices'][0]['message']['content']);
        // Separated by commas, as asked, though perhaps without spaces, or ending with a period.
        $tags = array_values(array_unique(array_filter(
            array_map(fn ($tag) => trim($tag, " \t\n\r.\"'"), preg_split('/[,\n]/', $generated_text)),
            fn ($tag) => $tag !== ''
        )));

        foreach ($tags as $tag) {
            if ($tag == 'legislation') {
                continue;
            }

            $sql = 'INSERT IGNORE INTO tags
                    SET bill_id=:bill_id,
                    tag=:tag,
                    ip="127.0.0.1",
                    date_created=now()';
            $stmt = $GLOBALS['dbh']->prepare($sql);
            $stmt->bindParam(":bill_id", $bill['id'], PDO::PARAM_INT);
            $stmt->bindParam(":tag", $tag, PDO::PARAM_STR);
            try {
                $stmt->execute();
            } catch (PDOException $e) {
                $log->put('Failed while adding auto-generated tag ($tag): ' . $e->getMessage(), 2);
                continue;
            }
        } // end foreach tags

        // The website's cached record of the bill lists its tags.
        \RsMachine\BillCache::forget($mc instanceof Memcached ? $mc : null, [$bill['id']]);

        $log->put('Auto-generated tags: ' . implode(', ', $tags), 2);
    }
} // end foreach bills
