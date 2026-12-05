import assert from 'node:assert/strict'
import { test } from 'node:test'
import { mergeSavedState } from '../react/merge-saved-state.ts'

test('`mergeSavedState()` takes the saved values except for fields edited while the save ran', () => {
    const submitted = {
        site_name: '  Trimmed  ',
        country: 'fr',
        city: 'Paris',
        tags: ['news', 'guides'],
        owner: null,
        manager: null,
    }

    assert.deepEqual(
        mergeSavedState(
            {
                ...submitted,
                country: 'uk',
                tags: ['news'],
                manager: [],
                draft: 'kept',
            },
            submitted,
            {
                site_name: 'Trimmed',
                country: 'fr',
                city: 'Paris',
                tags: ['guides', 'news'],
                owner: '3',
                manager: '4',
            },
        ),
        {
            site_name: 'Trimmed',
            country: 'uk',
            city: 'Paris',
            tags: ['news'],
            owner: '3',
            manager: [],
            draft: 'kept',
        },
    )
})

test('`mergeSavedState()` counts an equal copy of a submitted list as unchanged', () => {
    assert.deepEqual(
        mergeSavedState({ tags: ['news'] }, { tags: ['news'] }, { tags: [] }),
        { tags: [] },
    )
})
