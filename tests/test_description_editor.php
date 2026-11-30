<?php
declare(strict_types=1);
require __DIR__ . '/../src/health.php';
require __DIR__ . '/../src/description_editor.php';
function check(bool $ok, string $message): void {
    if (!$ok) { fwrite(STDERR, "FAIL: $message\n"); exit(1); }
}
$server = ['REQUEST_METHOD'=>'POST','HTTP_X_IDA_HEALTH_EDIT'=>'1','CONTENT_TYPE'=>'application/json; charset=utf-8',
    'HTTP_HOST'=>'example.test','HTTP_ORIGIN'=>'https://example.test','HTTPS'=>'on'];
check(description_request_allowed($server), 'same-origin HTTPS');
check(description_request_allowed(array_replace($server,['HTTP_HOST'=>'example.test:443'])), 'default HTTPS port');
check(description_request_allowed(array_replace($server,['HTTPS'=>'off','HTTP_HOST'=>'127.0.0.1:8080',
    'HTTP_ORIGIN'=>'http://127.0.0.1:8080'])), 'same-origin localhost');
foreach ([['HTTP_ORIGIN'=>'https://elsewhere.test'],['HTTP_ORIGIN'=>'null'],['HTTP_ORIGIN'=>''],
    ['HTTP_X_IDA_HEALTH_EDIT'=>''],['CONTENT_TYPE'=>'application/x-www-form-urlencoded'],
    ['REQUEST_METHOD'=>'GET'],['REQUEST_METHOD'=>'OPTIONS'],['HTTP_ORIGIN'=>'http://example.test'],
    ['HTTP_ORIGIN'=>'https://example.test:1234']] as $change) {
    check(!description_request_allowed(array_replace($server,$change)), 'reject unsafe request');
}
$input = ['computer_name'=>'example-01','description'=>'  New description & notes  ','previous_description'=>'Old description'];
check(description_input(json_encode($input)) === ['example-01','New description & notes','Old description'], 'input trimmed');
check(description_input(json_encode(array_replace($input,['description'=>'']))) === ['example-01','','Old description'], 'empty description');
check(description_input(json_encode(array_replace($input,['description'=>str_repeat('é',250)])))[1] === str_repeat('é',250), 'Unicode description');
foreach ([['computer_name'=>''],['computer_name'=>str_repeat('x',257)],['description'=>null],
    ['description'=>str_repeat('x',251)],['description'=>"line\nbreak"],['previous_description'=>null]] as $change) {
    try { description_input(json_encode(array_replace($input,$change))); check(false,'invalid input accepted'); }
    catch (InvalidArgumentException $e) {}
}
try { description_input('{'); check(false,'invalid JSON accepted'); } catch (JsonException $e) {}
$rows = [['computer_name'=>'example-01','description'=>'Database value'],['computer_name'=>'example-02']];
$rows = add_descriptions($rows,(object)['example-01'=>'Local override','example-02'=>' ']);
check($rows[0]['description']==='Local override' && $rows[0]['database_description']==='Database value' &&
    $rows[0]['description_overridden']===true,'database value retained under override');
check($rows[1]['description']==='' && $rows[1]['database_description']==='' &&
    $rows[1]['description_overridden']===false,'missing description');
// Verify the exact statement and bound parameters without a live database.
class TestStatement extends PDOStatement {
    public array $bound = [];
    public mixed $result = 'New description';
    public function execute(?array $params = null): bool { $this->bound = $params ?? []; return true; }
    public function fetchColumn(int $column = 0): mixed { return $this->result; }
}
class TestDatabase extends PDO {
    public string $sql = '';
    public TestStatement $statement;
    public function __construct() { $this->statement = new TestStatement(); }
    public function prepare(string $query, array $options = []): PDOStatement|false { $this->sql = $query; return $this->statement; }
}
$db = new TestDatabase();
check(save_description($db,'example-01','New description','Old description',[])==='New description','save result');
check($db->statement->bound===['computer'=>'example-01','description'=>'New description','previous'=>'Old description','configured'=>0],'bound values');
check(str_contains($db->sql,'DO UPDATE SET description = EXCLUDED.description') &&
    str_contains($db->sql,"COALESCE(target.description, '') = :previous"),'description-only optimistic update');
check(!str_contains($db->sql,'anydesk_address') && !str_contains($db->sql,'anydesk_updated_at'),'AnyDesk untouched');
$db->statement->result = false;
check(save_description($db,'example-01','New description','Old description',[])===null,'conflict or unknown computer');
check(save_description($db,'example-01','New description','Old description',['example-02'])===null,'outside selection');
$db->statement->result = '';
check(save_description($db,'example-02','','',['example-02'])==='' && $db->statement->bound['configured']===1,'blank description for selected computer');
echo "Description editor tests passed\n";
