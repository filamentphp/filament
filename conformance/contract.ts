// The schema generator can't start from a generic type, so contract-schema.mjs
// reads `MethodResponse` through this alias.

import type * as Contract from '../ui/core/contract'

export type MethodResponseRoot = Contract.MethodResponse
