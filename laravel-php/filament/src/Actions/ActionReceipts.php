<?php

namespace Filament\Actions;

use Illuminate\Database\Query\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use LogicException;
use stdClass;

/**
 * @phpstan-type Row object{id: string, identity: string, outcome: string, data: ?string, fingerprint: string}
 */
class ActionReceipts
{
    /** @internal The JSON Schema pattern of a request ID, which also can't be `.` or `..`. */
    public const string REQUEST_ID_PATTERN = '^[A-Za-z0-9._:-]{1,255}$';

    private function table(): Builder
    {
        // @phpstan-ignore filament.directQuery (Caller lookups use the scoped request key. Workers use the server-issued UUID.)
        return DB::table('filament_action_receipts')->useWritePdo();
    }

    /**
     * @internal
     *
     * @param  array<string, mixed>  $identity
     * @param  array<array-key, mixed>  $data
     * @return array{ActionReceipt, bool}
     */
    public function claim(array $identity, array $data, ?string $requestId = null, bool $accepted = false): array
    {
        if (! $accepted && DB::transactionLevel() !== 0) {
            throw new LogicException('Claim the receipt before starting a transaction so a rollback cannot erase it.');
        }

        $id = (string) Str::uuid();
        $key = $this->requestKey($identity['scope'], $requestId ?? $id);
        $fingerprint = hash('sha256', $this->encode([$identity, $data]));
        $outcome = $accepted ? 'accepted' : 'unknown';

        try {
            $this->table()->insert([
                'id' => $id,
                'request_key' => $key,
                'fingerprint' => $fingerprint,
                'identity' => $this->encode($identity),
                'outcome' => $outcome,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        } catch (UniqueConstraintViolationException $exception) {
            $row = $this->lookup($key);

            if ($row === null) {
                throw $exception;
            }

            abort_unless($row->fingerprint === $fingerprint, 409, 'This request ID belongs to a different action or input.');

            return [$this->receipt($row), false];
        }

        return [new ActionReceipt($id, $outcome), true];
    }

    /**
     * @internal
     *
     * @param  array<string, mixed>  $scope
     * @return array{ActionReceipt, array<string, mixed>}
     */
    public function find(array $scope, string $requestId): array
    {
        $row = $this->lookup($this->requestKey($scope, $requestId)) ?? abort(404);

        return [$this->receipt($row), $this->decode($row->identity)];
    }

    public function acceptedIdentity(string $id): ?ActionReceiptIdentity
    {
        /** @var string | null $identity */
        $identity = $this->table()->where('id', $id)->where('outcome', 'accepted')->value('identity');

        return $identity === null ? null : app(ActionReceiptIdentity::class, $this->decode($identity));
    }

    /** @internal */
    public function accept(string $id): bool
    {
        return $this->table()->where('id', $id)->where('outcome', 'unknown')->update([
            'outcome' => 'accepted',
            'updated_at' => now(),
        ]) === 1;
    }

    /** @param array<string, mixed> $data */
    public function complete(string $id, array $data = []): bool
    {
        return $this->settle($id, 'success', $data, accepted: true);
    }

    /** @param array<string, mixed> $data */
    public function fail(string $id, array $data = []): bool
    {
        return $this->settle($id, 'failure', $data, accepted: true);
    }

    /** @param array<string, mixed> $data */
    public function partialSuccess(string $id, array $data = []): bool
    {
        return $this->settle($id, 'partialSuccess', $data, accepted: true);
    }

    public function unknown(string $id): bool
    {
        return $this->settle($id, 'unknown', accepted: true);
    }

    /** @param array<string, mixed> $data */
    public function resolve(string $id, string $outcome, string $evidence, array $data = []): bool
    {
        if (blank($evidence) || ! in_array($outcome, ['success', 'failure', 'partialSuccess'], true)) {
            throw new InvalidArgumentException('Resolving an unknown action requires evidence and a confirmed outcome.');
        }

        return $this->settle($id, $outcome, $data, evidence: $evidence);
    }

    /**
     * @internal
     *
     * @param  array<string, mixed>  $data
     */
    public function settle(string $id, string $outcome, array $data = [], bool $accepted = false, ?string $evidence = null): bool
    {
        if (! in_array($outcome, ['success', 'failure', 'partialSuccess', 'halt', 'cancel', 'unknown'], true)) {
            throw new InvalidArgumentException('Invalid action outcome.');
        }

        return $this->table()->where('id', $id)->where('outcome', $accepted ? 'accepted' : 'unknown')->update([
            'outcome' => $outcome,
            'data' => $this->encode($data),
            'evidence' => $evidence,
            'updated_at' => now(),
        ]) === 1;
    }

    /** @internal */
    public static function isValidRequestId(string $requestId): bool
    {
        return ! in_array($requestId, ['.', '..'], true) && preg_match('/' . self::REQUEST_ID_PATTERN . '/D', $requestId) === 1;
    }

    private function requestKey(mixed $scope, string $requestId): string
    {
        abort_unless(self::isValidRequestId($requestId), 422, 'Invalid request ID.');

        return hash('sha256', $this->encode([$scope, $requestId]));
    }

    /** @return (Row&stdClass) | null */
    private function lookup(string $key): ?stdClass
    {
        /** @var (Row&stdClass) | null */
        return $this->table()->where('request_key', $key)->first();
    }

    /** @param Row&stdClass $row */
    private function receipt(stdClass $row): ActionReceipt
    {
        return new ActionReceipt($row->id, $row->outcome, $row->data === null ? [] : $this->decode($row->data));
    }

    /** @return array<string, mixed> */
    private function decode(string $json): array
    {
        /** @var array<string, mixed> */
        return json_decode($json, true, flags: JSON_THROW_ON_ERROR);
    }

    /** @param array<array-key, mixed> $data */
    private function encode(array $data): string
    {
        return json_encode($this->canonical($data), JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);
    }

    private function canonical(mixed $value): mixed
    {
        if ($value instanceof stdClass) {
            $fields = get_object_vars($value);
            ksort($fields, SORT_STRING);

            return (object) array_map($this->canonical(...), $fields);
        }

        if (! is_array($value)) {
            if (! is_scalar($value) && ($value !== null)) {
                throw new InvalidArgumentException('Receipt values must be JSON data.');
            }

            return $value;
        }

        if (! array_is_list($value)) {
            ksort($value, SORT_STRING);

            return (object) array_map($this->canonical(...), $value);
        }

        return array_map($this->canonical(...), $value);
    }
}
