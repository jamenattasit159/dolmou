<?php
declare(strict_types=1);

require_once __DIR__.'/Tickets.php';

function rateTicket(array $actor,array $input): array
{
    if ($actor['role'] !== 'receiver') {
        throw new RuntimeException('เฉพาะหน่วยงานปลายทางเท่านั้นที่ประเมินได้',403);
    }
    $id = $input['id'] ?? null;
    $score = $input['score'] ?? null;
    $request = $input['request_id'] ?? null;
    ticketInput(count($input)===3 && is_int($id) && is_int($score) && $score>=1 && $score<=5);
    return transaction(function() use ($actor,$id,$score,$request) {
        $prior = previousCommand($actor,$request,'rate',$id);
        $row = ticket($actor,$id,true);
        if ($row['status'] !== 'closed') {
            throw new RuntimeException('ประเมินได้หลังปิดเรื่องแล้วเท่านั้น',409);
        }
        if ($prior===null) {
            // A current read after locking the ticket also sees a concurrent colleague's rating.
            $existing = db()->prepare('SELECT ticket_id FROM ratings WHERE ticket_id=? FOR UPDATE');
            $existing->execute([$id]);
            if ($existing->fetchColumn()) {
                throw new RuntimeException('เรื่องนี้ได้รับการประเมินแล้ว',409);
            }
            db()->prepare('INSERT INTO ratings (ticket_id,user_id,score) VALUES (?,?,?)')
                ->execute([$id,$actor['id'],$score]);
            saveCommand($actor,$request,'rate',$id,$id);
        }
        return ['id'=>$id,'rated'=>true];
    });
}

function reportCounts(array $counts): array
{
    $counts['rating_average'] = $counts['rating_count']
        ? round($counts['score_sum']/$counts['rating_count'],2) : null;
    unset($counts['score_sum']);
    return $counts;
}

function summary(array $actor,array $filters): array
{
    $where = ticketScope($actor);
    ticketInput(!array_diff(array_keys($filters),['from','to']));
    $params = [$actor['agency']];
    foreach (['from'=>'>=','to'=>'<='] as $key=>$operator) {
        if (array_key_exists($key,$filters)) {
            $where .= " AND t.visit_date $operator ?";
            $params[] = ticketDate($filters[$key]);
        }
    }
    ticketInput(!isset($filters['from'],$filters['to']) || $filters['from'] <= $filters['to']);
    $stmt = db()->prepare("SELECT t.receiver_id,a.name receiver_name,COUNT(*) total,
        SUM(t.status='pending') pending,SUM(t.status='processing') processing,
        SUM(t.status='blocked') blocked,SUM(t.status='closed') closed,
        COUNT(r.score) rating_count,COALESCE(SUM(r.score),0) score_sum
        FROM tickets t JOIN agencies a ON a.id=t.receiver_id LEFT JOIN ratings r ON r.ticket_id=t.id
        WHERE $where GROUP BY t.receiver_id,a.name ORDER BY a.name,t.receiver_id");
    $stmt->execute($params);
    $totals = array_fill_keys(['total','pending','processing','blocked','closed','rating_count','score_sum'],0);
    $breakdown = [];
    foreach ($stmt as $row) {
        foreach ($totals as $key=>$value) {
            $row[$key] = (int)$row[$key];
            $totals[$key] += $row[$key];
        }
        if ($actor['role']==='sender') {
            $breakdown[] = reportCounts($row);
        }
    }
    return reportCounts($totals) + ($actor['role']==='sender' ? ['by_receiver'=>$breakdown] : []);
}

function reportCsv(array $report): string
{
    $stream = fopen('php://memory','w+');
    fwrite($stream,"\xEF\xBB\xBF");
    fputcsv($stream,['หน่วยงาน','รวม','รอรับเรื่อง','กำลังดำเนินการ','ติดปัญหา','เสร็จสิ้น','จำนวนประเมิน','คะแนนเฉลี่ย'],',','"','',"\r\n");
    foreach ([$report,...($report['by_receiver'] ?? [])] as $row) {
        $name = $row['receiver_name'] ?? 'รวมทั้งหมด';
        // The agency name is the only user-controlled text in this export.
        if (preg_match('/^[\p{Z}\p{C}]*[=+@＝＋＠－-]/u',$name)) {
            $name = "'".$name;
        }
        fputcsv($stream,[$name,$row['total'],$row['pending'],$row['processing'],$row['blocked'],
            $row['closed'],$row['rating_count'],$row['rating_average']],',','"','',"\r\n");
    }
    rewind($stream);
    $csv = stream_get_contents($stream);
    fclose($stream);
    return $csv;
}
