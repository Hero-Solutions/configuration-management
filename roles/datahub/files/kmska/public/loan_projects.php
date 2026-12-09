<?php
declare(strict_types=1);

// Table/column names are code constants. Request parameters never become SQL identifiers.
function columns(string $alias, string $names): string
{
    return implode(', ', array_map(static function (string $name) use ($alias): string {
        return "{$alias}.`{$name}`";
    }, explode(' ', $names)));
}

function selectedIds(string $column, array $ids, array &$parameters): string
{
    array_push($parameters, ...$ids);
    return $column . ' IN (' . implode(', ', array_fill(0, count($ids), '?')) . ')';
}

function scopeCondition(string $kind, string $alias, ?array $ids, array &$parameters): string
{
    if ($kind === 'exhibition') {
        return $ids === null ? '1=1' : selectedIds("{$alias}.ExhibitionID", $ids, $parameters);
    }
    if ($kind === 'loan') {
        return $ids === null ? '1=1' : 'EXISTS (SELECT 1 FROM ExhLoanXrefs scope_el
            WHERE scope_el.LoanID = ' . $alias . '.LoanID AND '
            . selectedIds('scope_el.ExhibitionID', $ids, $parameters) . ')';
    }
    throw new InvalidArgumentException('Unknown scope.');
}

function objectScopeJoin(string $alias, ?array $ids, array &$parameters): string
{
    $exhibition = scopeCondition('exhibition', 'scope_eo', $ids, $parameters);
    $loan = scopeCondition('loan', 'scope_lo', $ids, $parameters);
    // Build one independent set instead of searching both relationship tables for each object.
    // UNION removes repeated memberships, so objects and their titles are not duplicated.
    return 'INNER JOIN (
        SELECT scope_eo.ObjectID FROM ExhObjXrefs scope_eo WHERE ' . $exhibition . '
        UNION
        SELECT scope_lo.ObjectID FROM LoanObjXrefs scope_lo WHERE ' . $loan . '
    ) scope_objects ON scope_objects.ObjectID = ' . $alias . '.ObjectID';
}

function linkedRecordJoin(string $alias, ?array $ids, array &$parameters): string
{
    $loan = scopeCondition('loan', 'linked_l', $ids, $parameters);
    $objects = objectScopeJoin('linked_o', $ids, $parameters);
    // Resolve relevant records once, independently of every media or constituent relationship.
    // Keep the source table in the key: a loan and an object may have the same numeric ID.
    // LONGTEXT IDs cannot be fully indexed in a derived table. Add a bounded lookup key,
    // but still compare the complete ID so shared prefixes never match unrelated records.
    return 'INNER JOIN (
        SELECT 81 AS TableID, linked_l.LoanID AS ID,
            CAST(SUBSTR(linked_l.LoanID, 1, 32) AS CHAR(32)) AS IDPrefix
        FROM Loans linked_l WHERE ' . $loan . '
        UNION
        SELECT 108 AS TableID, linked_o.ObjectID AS ID,
            CAST(SUBSTR(linked_o.ObjectID, 1, 32) AS CHAR(32)) AS IDPrefix
        FROM Objects linked_o ' . $objects . '
    ) scope_records ON scope_records.TableID = ' . $alias . '.TableID
        AND scope_records.IDPrefix = CAST(SUBSTR(' . $alias . '.ID, 1, 32) AS CHAR(32))
        AND scope_records.ID = ' . $alias . '.ID';
}

/** Returns a fixed SELECT with positional bindings, suitable for MySQL native prepares. */
function datasetQuery(string $dataset, array $config): array
{
    $parameters = [];
    $ids = $config['exhibition_ids'];
    switch ($dataset) {
        case 'exhibitions':
            $where = scopeCondition('exhibition', 'e', $ids, $parameters);
            $sql = 'SELECT ' . columns('e', 'ExhibitionID ProjectNumber ExhTitle DisplayDate ExhDepartment ExhibitionTitleID')
                . ', d.Department FROM Exhibitions e LEFT JOIN Departments d ON d.DepartmentID = e.ExhDepartment
                WHERE ' . $where . ' ORDER BY e.ExhibitionID';
            break;
        case 'loans':
            $where = scopeCondition('loan', 'l', $ids, $parameters);
            $sql = 'SELECT ' . columns('l', 'LoanID LoanNumber LoanPurposeID LoanIn SortNumber DepartmentID Mnemonic LoanStatusID PrimaryConXrefID BeginISODate EndISODate DispBegISODate DispEndISODate Remarks Contact Description DepositorText DepositorDesignee RequestedBy ApprovedBy RequestDate ApprovedDate OrigLoanEndDate LoanDateQualifier DisplayDateQualifier LoanRenewalISODate AgreementReceivedISODate AgreementSentISODate IsForeignLender LoanConditions HasSpecialRequirements SpecialRequirements InsuranceContact InsuranceRemarks InsuranceFromLender InsuranceFromPreviousVenue InsuranceAtVenue InsuranceReturn IndemnityFromLender IndemnityFromPreviousVenue IndemnityAtVenue IndemnityReturn LightExpDaysPerWeek lightExpHoursPerDay')
                . ', ls.LoanStatus, d.Department FROM Loans l
                LEFT JOIN LoanStatuses ls ON ls.LoanStatusID = l.LoanStatusID
                LEFT JOIN Departments d ON d.DepartmentID = l.DepartmentID
                WHERE ' . $where . ' ORDER BY l.LoanID';
            break;
        case 'exhibition_objects':
            $where = scopeCondition('exhibition', 'eo', $ids, $parameters);
            $sql = 'SELECT ' . columns('eo', 'ExhObjXrefID ExhibitionID ObjectID DEXID')
                . ' FROM ExhObjXrefs eo WHERE ' . $where . ' ORDER BY eo.ExhObjXrefID';
            break;
        case 'exhibition_loans':
            $where = scopeCondition('exhibition', 'el', $ids, $parameters);
            // Only the relationship is known here, not its source row PK. Return a set of pairs.
            $sql = 'SELECT DISTINCT el.ExhibitionID, el.LoanID FROM ExhLoanXrefs el WHERE '
                . $where . ' ORDER BY el.ExhibitionID, el.LoanID';
            break;
        case 'loan_objects':
            $where = scopeCondition('loan', 'lo', $ids, $parameters);
            $sql = 'SELECT ' . columns('lo', 'LoanObjXrefID LoanID ObjectID LoanObjectStatusID LenderObjectNumber LenderCreditLine LoanObjStatusDateISO LoanObjStatusNotes RequestedDateISO Remarks Conditions SpecialConditions SpecialRequirements IsCourierRequired CourierRequirements Photography Description Catalogues LightExpLuxPerHour LoanFee ConservationFee CrateFee ISOLoanPaidDate ISOConservationPaidDate ISOCratePaidDate InsuranceValueID AppraisalValueID IndemnityRequestedValue IndemnityRequestedDateISO IndemnityReceivedValue IndemnityReceivedDateISO InsuranceFee InsuranceFeePaidDateISO OtherFees OtherFeesPaidDateISO FeeBillingRemarks InsIndemRespID ManageIndemnity')
                . ', ls.LoanObjectStatus FROM LoanObjXrefs lo
                LEFT JOIN LoanObjStatuses ls ON ls.LoanObjectStatusID = lo.LoanObjectStatusID
                WHERE ' . $where . ' ORDER BY lo.LoanObjXrefID';
            break;
        case 'objects':
            $join = objectScopeJoin('o', $ids, $parameters);
            $sql = 'SELECT ' . columns('o', 'ObjectID ObjectNumber SortNumber PhysicalParentID DepartmentID ObjectName Dated')
                . ' FROM Objects o ' . $join . ' ORDER BY o.ObjectID';
            break;
        case 'object_titles':
            $join = objectScopeJoin('ot', $ids, $parameters);
            $sql = 'SELECT ' . columns('ot', 'TitleID ObjectID Title TitleTypeID LanguageID DisplayOrder Displayed Active IsExhTitle')
                . ' FROM ObjTitles ot ' . $join . ' ORDER BY ot.TitleID';
            break;
        case 'parties':
            $join = linkedRecordJoin('cx', $ids, $parameters);
            // No fallback to the default constituent name: it could defeat a masked relation.
            // Do not reproduce the original self-join; each detail retains its own source identity.
            $sql = 'SELECT ' . columns('cx', 'ConXrefID TableID ID RoleID DisplayOrder Displayed Active ConXrefSetID')
                . ', ' . columns('cd', 'ConXrefDetailID ConstituentID NameID AddressID RoleTypeID DepartmentID UnMasked Remarks Prefix Suffix DisplayDate BeginISODate EndISODate')
                . ', r.Role, can.DisplayName, c.SystemFlag,
                a.ConAddressID, a.DisplayName1 AS AddressName1, a.DisplayName2 AS AddressName2,
                a.StreetLine1, a.StreetLine2, a.StreetLine3, a.City, a.State, a.ZipCode, a.CountryID,
                co.Country, a.AddressTypeID, aty.AddressType, a.AddressFormatID, af.AddressFormat,
                a.Active AS AddressActive, a.DefaultShipping, a.DefaultBilling, a.DefaultMailing
                FROM ConXrefs cx ' . $join . '
                INNER JOIN ConXrefDetails cd ON cd.ConXrefID = cx.ConXrefID
                INNER JOIN Constituents c ON c.ConstituentID = cd.ConstituentID
                INNER JOIN ConAltNames can ON can.AltNameID = cd.NameID AND can.ConstituentID = cd.ConstituentID
                LEFT JOIN Roles r ON r.RoleID = cx.RoleID
                LEFT JOIN ConAddress a ON a.ConAddressID = cd.AddressID AND a.ConstituentID = cd.ConstituentID
                LEFT JOIN Countries co ON co.CountryID = a.CountryID
                LEFT JOIN AddressTypes aty ON aty.AddressTypeID = a.AddressTypeID
                LEFT JOIN AddressFormats af ON af.AddressFormatID = a.AddressFormatID
                ORDER BY cd.ConXrefDetailID';
            break;
        case 'documents':
            $join = linkedRecordJoin('mx', $ids, $parameters);
            $departments = $config['document_departments'] === [] ? '1=0'
                : selectedIds('m.DepartmentID', $config['document_departments'], $parameters);
            // Metadata only. Never expose MediaPaths or build file download URLs from source paths.
            $sql = 'SELECT ' . columns('mx', 'MediaXrefID TableID ID MediaMasterID PrimaryDisplay Rank DisplayOrder DisplayInReport Relation Remarks')
                . ', m.MediaView, m.PublicCaption, m.DepartmentID, m.PublicAccess,
                pr.RenditionID AS PrimaryRenditionID, pr.RenditionNumber AS PrimaryRenditionNumber,
                pf.FileID AS PrimaryFileID, pf.FileName AS PrimaryFileName,
                pf.IsConfidential AS PrimaryFileIsConfidential, pf.FormatID AS PrimaryFormatID,
                pft.Format AS PrimaryFormat, pt.MediaType AS PrimaryMediaType, pt.IsDigital AS PrimaryIsDigital,
                dr.RenditionID AS DisplayRenditionID, dr.RenditionNumber AS DisplayRenditionNumber,
                df.FileID AS DisplayFileID, df.FileName AS DisplayFileName,
                df.IsConfidential AS DisplayFileIsConfidential, df.FormatID AS DisplayFormatID,
                dft.Format AS DisplayFormat, dt.MediaType AS DisplayMediaType, dt.IsDigital AS DisplayIsDigital
                FROM MediaXrefs mx ' . $join . '
                INNER JOIN MediaMaster m ON m.MediaMasterID = mx.MediaMasterID
                LEFT JOIN MediaRenditions pr ON pr.RenditionID = m.PrimaryRendID AND pr.MediaMasterID = m.MediaMasterID
                LEFT JOIN MediaFiles pf ON pf.FileID = pr.PrimaryFileID AND pf.RenditionID = pr.RenditionID
                LEFT JOIN MediaFormats pft ON pft.FormatID = pf.FormatID
                LEFT JOIN MediaTypes pt ON pt.MediaTypeID = pr.MediaTypeID
                LEFT JOIN MediaRenditions dr ON dr.RenditionID = m.DisplayRendID AND dr.MediaMasterID = m.MediaMasterID
                LEFT JOIN MediaFiles df ON df.FileID = dr.PrimaryFileID AND df.RenditionID = dr.RenditionID
                LEFT JOIN MediaFormats dft ON dft.FormatID = df.FormatID
                LEFT JOIN MediaTypes dt ON dt.MediaTypeID = dr.MediaTypeID
                WHERE ' . $departments . '
                AND (pf.FileID IS NOT NULL OR df.FileID IS NOT NULL)
                AND (pf.FileID IS NULL OR pf.IsConfidential = \'0\')
                AND (df.FileID IS NULL OR df.IsConfidential = \'0\')
                ORDER BY mx.MediaXrefID';
            break;
        case 'shipments':
            $where = scopeCondition('loan', 'sl', $ids, $parameters);
            // Source PK of ShipLoanXrefs is unknown; preserve distinct tuples, not a guessed unique pair.
            $sql = 'SELECT DISTINCT sl.LoanID, ' . columns('s', 'ShipmentID ShipmentNumber ActArrivalDate ActShipDate EstArrivalDate EstShipDate ShipFromNameID ShipToNameID')
                . ', sl.ShipStatus, sl.Remarks FROM ShipLoanXrefs sl
                INNER JOIN Shipments s ON s.ShipmentID = sl.ShipmentID
                WHERE ' . $where . ' ORDER BY sl.LoanID, s.ShipmentID, sl.ShipStatus, sl.Remarks';
            break;
        default:
            throw new InvalidArgumentException('Unknown dataset.');
    }
    return [$sql, $parameters];
}

const SCHEMA_VERSION = 2;
const DATASETS = ['exhibitions', 'loans', 'exhibition_objects', 'exhibition_loans',
    'loan_objects', 'objects', 'object_titles', 'parties', 'documents', 'shipments'];

final class ApiProblem extends RuntimeException
{
    /** @var int */
    public $status;

    /** @var string */
    public $errorCode;

    public function __construct(int $status, string $errorCode, string $message)
    {
        parent::__construct($message);
        $this->status = $status;
        $this->errorCode = $errorCode;
    }
}

function response(int $status, array $body): array
{
    $headers = ['Content-Type' => 'application/json; charset=utf-8', 'Cache-Control' => 'no-store',
        'X-Content-Type-Options' => 'nosniff'];
    if ($status === 401) {
        $headers['WWW-Authenticate'] = 'Basic realm="TMS API", charset="UTF-8"';
    } elseif ($status === 405) {
        $headers['Allow'] = 'GET';
    } elseif ($status === 503) {
        $headers['Retry-After'] = '60';
    }
    $json = json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if ($json === false) {
        throw new RuntimeException('Response could not be encoded as JSON.');
    }
    return ['status' => $status, 'headers' => $headers, 'body' => $json];
}

function validateConfig(array $config): void
{
    if (!array_key_exists('exhibition_ids', $config)
        || !is_array($config['document_departments'] ?? null)) {
        throw new ApiProblem(503, 'configuration_required', 'API configuration incomplete.');
    }
    $username = $config['basic_auth']['username'] ?? null;
    $passwordHash = $config['basic_auth']['password_hash'] ?? null;
    if (!is_string($username) || $username === '' || strpos($username, 'CHANGE_ME') !== false
        || preg_match('/[:\x00-\x1f\x7f]/', $username) || !is_string($passwordHash)
        || password_get_info($passwordHash)['algoName'] === 'unknown') {
        throw new ApiProblem(503, 'configuration_required', 'HTTP Basic authentication is not configured.');
    }
    $ids = $config['exhibition_ids'];
    if ($ids !== null && (!is_array($ids) || $ids === [] || count($ids) > 1000)) {
        throw new ApiProblem(503, 'configuration_required', 'Invalid exhibition selection.');
    }
    foreach (array_merge($ids ?? [], $config['document_departments']) as $id) {
        if ((!is_int($id) && !is_string($id)) || !preg_match('/^[0-9]{1,18}$/D', (string) $id)) {
            throw new ApiProblem(503, 'configuration_required', 'Invalid configured ID.');
        }
    }
}

function authenticate(array $config, array $server): string
{
    $username = null;
    $password = null;
    $authorization = $server['HTTP_AUTHORIZATION'] ?? $server['REDIRECT_HTTP_AUTHORIZATION'] ?? null;
    if (is_string($authorization)) {
        if (preg_match('/^Basic ([A-Za-z0-9+\/]+={0,2})$/iD', $authorization, $match)) {
            $decoded = base64_decode($match[1], true);
            if (is_string($decoded) && strpos($decoded, ':') !== false) {
                [$username, $password] = explode(':', $decoded, 2);
            }
        }
    } elseif ($authorization === null) {
        // Some PHP SAPIs expose the parsed credentials instead of the raw Authorization header.
        $username = $server['PHP_AUTH_USER'] ?? null;
        $password = $server['PHP_AUTH_PW'] ?? null;
    }
    if (!is_string($username) || !is_string($password) || $password === ''
        || preg_match('/[:\x00-\x1f\x7f]/', $username) || preg_match('/[\x00-\x1f\x7f]/', $password)
        || (password_get_info($config['basic_auth']['password_hash'])['algoName'] === 'bcrypt' && strlen($password) > 72)) {
        throw new ApiProblem(401, 'unauthorized', 'Valid HTTP Basic credentials are required.');
    }
    $validUsername = hash_equals($config['basic_auth']['username'], $username);
    $validPassword = password_verify($password, $config['basic_auth']['password_hash']);
    if (!$validUsername || !$validPassword) {
        throw new ApiProblem(401, 'unauthorized', 'Valid HTTP Basic credentials are required.');
    }
    return $password;
}

function pageNumber(array $query, string $name, int $default, int $min, int $max): int
{
    $value = $query[$name] ?? (string) $default;
    if (!is_string($value) || !preg_match('/^(0|[1-9][0-9]{0,17})$/D', $value)
        || (int) $value < $min || (int) $value > $max) {
        throw new ApiProblem(400, 'invalid_parameter', "Invalid {$name}.");
    }
    return (int) $value;
}

/** The connection factory is explicit so offline tests cannot accidentally load a live connection. */
function handleRequest(array $config, array $server, array $query, callable $connect): array
{
    $stage = 'request';
    $authenticatedPassword = null;
    try {
        if (($server['REQUEST_METHOD'] ?? '') !== 'GET') {
            throw new ApiProblem(405, 'method_not_allowed', 'Only GET is supported.');
        }
        if (!in_array(strtolower((string) ($server['HTTPS'] ?? '')), ['on', '1'], true)) {
            throw new ApiProblem(400, 'https_required', 'Use HTTPS.');
        }
        validateConfig($config);
        $authenticatedPassword = authenticate($config, $server);
        foreach ($query as $name => $value) {
            if (!in_array($name, ['dataset', 'offset', 'limit'], true) || !is_string($value)) {
                throw new ApiProblem(400, 'invalid_parameter', 'Unknown or malformed parameter.');
            }
        }
        $metadata = ['schema_version' => SCHEMA_VERSION, 'scope' => ['exhibition_ids' => $config['exhibition_ids']]];
        if (!isset($query['dataset'])) {
            if (isset($query['offset']) || isset($query['limit'])) {
                throw new ApiProblem(400, 'dataset_required', 'Select a dataset for pagination.');
            }
            $datasets = [];
            foreach (DATASETS as $name) {
                $enabled = !($name === 'documents' && $config['document_departments'] === []);
                $datasets[$name] = ['enabled' => $enabled];
            }
            return response(200, $metadata + ['datasets' => $datasets, 'max_limit' => 1000]);
        }
        $dataset = $query['dataset'];
        if (!in_array($dataset, DATASETS, true)) {
            throw new ApiProblem(404, 'unknown_dataset', 'Unknown dataset.');
        }
        if ($dataset === 'documents' && $config['document_departments'] === []) {
            throw new ApiProblem(503, 'visibility_required', 'Configure the visibility policy for this dataset.');
        }
        $limit = pageNumber($query, 'limit', 500, 1, 1000);
        $offset = pageNumber($query, 'offset', 0, 0, PHP_INT_MAX - 1001);
        $stage = 'query';
        [$sql, $parameters] = datasetQuery($dataset, $config);
        $stage = 'connect';
        $pdo = $connect();
        $stage = 'prepare';
        $statement = $pdo->prepare($sql . ' LIMIT ? OFFSET ?');
        foreach ($parameters as $index => $value) {
            $statement->bindValue($index + 1, (string) $value, PDO::PARAM_STR);
        }
        $statement->bindValue(count($parameters) + 1, $limit + 1, PDO::PARAM_INT);
        $statement->bindValue(count($parameters) + 2, $offset, PDO::PARAM_INT);
        $stage = 'execute';
        $statement->execute();
        $stage = 'fetch';
        $rows = $statement->fetchAll(PDO::FETCH_ASSOC);
        $hasMore = count($rows) > $limit;
        $rows = array_slice($rows, 0, $limit);
        // Legacy mirrors store all source values as text; keep the contract identical for the new mirror.
        foreach ($rows as &$row) {
            foreach ($row as &$value) {
                if ($value !== null) {
                    $value = (string) $value;
                }
            }
            unset($value);
            if ($dataset === 'documents') {
                foreach (['PrimaryFileName', 'DisplayFileName'] as $field) {
                    if ($row[$field] !== null) {
                        $row[$field] = basename(str_replace('\\', '/', $row[$field]));
                    }
                }
            }
        }
        unset($row);
        $stage = 'encode';
        $result = response(200, $metadata + ['dataset' => $dataset, 'offset' => $offset,
            'limit' => $limit, 'count' => count($rows), 'next_offset' => $hasMore ? $offset + $limit : null,
            'data' => $rows]);
        return $result;
    } catch (ApiProblem $error) {
        return response($error->status, ['error' => ['code' => $error->errorCode, 'message' => $error->getMessage()]]);
    } catch (Throwable $error) {
        // Log only structured diagnostics. Detailed responses require successful authentication.
        $details = ['stage' => $stage, 'type' => get_class($error), 'line' => $error->getLine()];
        if ($error instanceof PDOException) {
            $sqlState = (string) ($error->errorInfo[0] ?? $error->getCode());
            if (preg_match('/^[A-Z0-9]{5}$/D', $sqlState)) {
                $details['sqlstate'] = $sqlState;
            }
            if (isset($error->errorInfo[1]) && is_numeric($error->errorInfo[1])) {
                $details['driver_code'] = (int) $error->errorInfo[1];
            }
        }
        if ($stage === 'connect') {
            $hasMysqlDriver = class_exists('PDO') && in_array('mysql', PDO::getAvailableDrivers(), true);
            $details['mysql_driver'] = $hasMysqlDriver ? 'present' : 'missing';
        }
        $diagnostic = 'TMS API request failed:';
        foreach ($details as $key => $value) {
            $diagnostic .= ' ' . $key . '=' . $value;
        }
        error_log($diagnostic);
        $failure = ['code' => 'export_failed', 'message' => 'The dataset could not be read.'];
        if ($authenticatedPassword !== null) {
            $redactions = [];
            foreach ([$config['database']['dsn'] ?? null, $config['database']['username'] ?? null,
                $config['database']['password'] ?? null, $config['basic_auth']['username'] ?? null,
                $config['basic_auth']['password_hash'] ?? null, $authenticatedPassword,
                $server['HTTP_AUTHORIZATION'] ?? $server['REDIRECT_HTTP_AUTHORIZATION'] ?? null] as $secret) {
                if (is_string($secret) && $secret !== '') {
                    $redactions[$secret] = '[redacted]';
                }
            }
            $message = strtr($error->getMessage(), $redactions);
            // Invalid bytes in a driver error must not break the JSON error response.
            $failure['message'] = json_decode(json_encode($message, JSON_INVALID_UTF8_SUBSTITUTE), true);
            $failure += $details;
        }
        return response(500, ['error' => $failure]);
    }
}

// Including this file only defines the library, allowing isolated local tests without a web server.
if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') !== __FILE__) {
    return;
}

ini_set('display_errors', '0');
try {
    $config = json_decode(file_get_contents(dirname(__DIR__, 2) . '/shared/kmska.json'), true, 512, JSON_THROW_ON_ERROR);
    $config['exhibition_ids'] = null;
    $config['document_departments'] = ['8', '28', '14', '16', '11', '58', '32', '12', '47', '45'];
} catch (Throwable $error) {
    http_response_code(503);
    header('Content-Type: application/json; charset=utf-8');
    echo '{"error":{"code":"configuration_required","message":"API configuration incomplete."}}';
    exit;
}
$response = handleRequest($config, $_SERVER, $_GET, static function () use ($config): PDO {
    $db = $config['database'];
    if (strpos($db['dsn'], 'mysql:') !== 0 || strpos($db['dsn'], 'charset=utf8mb4') === false) {
        throw new RuntimeException('Expected a MySQL utf8mb4 connection.');
    }
    return new PDO($db['dsn'], $db['username'], $db['password'], [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_EMULATE_PREPARES => false,
        PDO::ATTR_STRINGIFY_FETCHES => true,
        PDO::ATTR_TIMEOUT => 10,
    ]);
});
http_response_code($response['status']);
foreach ($response['headers'] as $name => $value) {
    header($name . ': ' . $value);
}
echo $response['body'];
