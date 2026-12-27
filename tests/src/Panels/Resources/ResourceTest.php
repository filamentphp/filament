<?php

use Filament\Actions\EditAction;
use Filament\Facades\Filament;
use Filament\Tests\Fixtures\Models\Department;
use Filament\Tests\Fixtures\Models\Post;
use Filament\Tests\Fixtures\Models\Ticket;
use Filament\Tests\Fixtures\Policies\DepartmentPolicy;
use Filament\Tests\Fixtures\Policies\TicketPolicy;
use Filament\Tests\Fixtures\Resources\Departments\EditAuthorizationDepartmentResource;
use Filament\Tests\Fixtures\Resources\Departments\Pages\EditDepartment;
use Filament\Tests\Fixtures\Resources\PostCategories\PostCategoryResource;
use Filament\Tests\Fixtures\Resources\Posts\PostResource;
use Filament\Tests\Fixtures\Resources\Shop\OrderInvoiceResource;
use Filament\Tests\Fixtures\Resources\Shop\OrderResource;
use Filament\Tests\Fixtures\Resources\Shop\Products\ProductResource;
use Filament\Tests\Fixtures\Resources\Tickets\TicketResource;
use Filament\Tests\Panels\Resources\TestCase;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\Access\Response;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

use function Filament\Tests\livewire;

uses(TestCase::class);

it('can retrieve the model query using `getEloquentQuery()`', function (): void {
    expect(PostResource::getEloquentQuery())
        ->toBeInstanceOf(Builder::class)
        ->getModel()->toBeInstanceOf(Post::class);
});

describe('slugs', function (): void {
    it('can generate a slug based on the model name', function (): void {
        expect(PostResource::getSlug())
            ->toBe('posts');
    });

    it('can generate a slug based on the multi-word model name', function (): void {
        expect(PostCategoryResource::getSlug())
            ->toBe('post-categories');
    });

    it('can generate a nested slug based on the model name', function (): void {
        expect(ProductResource::getSlug())
            ->toBe('shop/products');
    });

    it('can generate a nested slug based on the model name with a resource outside of its directory', function (): void {
        expect(OrderResource::getSlug())
            ->toBe('shop/orders');
    });

    it('can generate a nested slug based on the multi-word model name', function (): void {
        expect(OrderInvoiceResource::getSlug())
            ->toBe('shop/order-invoices');
    });
});

describe('model labels', function (): void {
    it('can generate a label based on the model name', function (): void {
        expect(PostResource::getModelLabel())
            ->toBe('post');
    });

    it('can generate a label based on the multi-word model name', function (): void {
        expect(PostCategoryResource::getModelLabel())
            ->toBe('post category');
    });

    it('can generate a plural label based on the model name and locale', function (): void {
        $originalLocale = app()->getLocale();

        app()->setLocale('en');
        expect(PostResource::getPluralModelLabel())
            ->toBe('posts');

        app()->setLocale('id');
        expect(PostResource::getPluralModelLabel())
            ->toBe('post');

        app()->setLocale($originalLocale);
    });

    it('can generate a plural label based on the multi-word model name and locale', function (): void {
        $originalLocale = app()->getLocale();

        app()->setLocale('en');
        expect(PostCategoryResource::getPluralModelLabel())
            ->toBe('post categories');

        app()->setLocale('id');
        expect(PostCategoryResource::getPluralModelLabel())
            ->toBe('post category');

        app()->setLocale($originalLocale);
    });

    it('capitalizes `i` as `İ` in title case labels for Turkish', function (): void {
        app()->setLocale('tr');

        $resource = new class extends PostResource
        {
            protected static ?string $modelLabel = 'ileti';

            protected static ?string $pluralModelLabel = 'iletiler';
        };

        expect($resource::getTitleCaseModelLabel())
            ->toBe('İleti')
            ->and($resource::getTitleCasePluralModelLabel())
            ->toBe('İletiler');
    });

});

describe('records', function (): void {
    it('can retrieve a record title using `getRecordTitle()`', function (): void {
        $post = Post::factory()->create();

        expect(PostResource::getRecordTitle($post))
            ->toBe($post->title);
    });

    it('can resolve a record using `resolveRecordRouteBinding()`', function (): void {
        $post = Post::factory()->create();

        expect(PostResource::resolveRecordRouteBinding($post->getKey()))
            ->toBeSameModel($post);
    });
});

describe('URLs', function (): void {
    it('can retrieve a page URL using `getUrl()`', function (): void {
        $post = Post::factory()->create();
        $resourceSlug = PostResource::getSlug();

        expect(PostResource::getUrl('create'))
            ->toContain($resourceSlug)
            ->toContain('create');
        expect(PostResource::getUrl('edit', ['record' => $post]))
            ->toContain($resourceSlug)
            ->toContain(strval($post->getRouteKey()));
        expect(PostResource::getUrl('index'))->toContain($resourceSlug);
        expect(PostResource::getUrl('view', ['record' => $post]))
            ->toContain($resourceSlug)
            ->toContain(strval($post->getRouteKey()));
    });

    it('can retrieve a page URL from its model using `getResourceUrl()`', function (): void {
        $post = Post::factory()->create();

        expect(Filament::getResourceUrl($post, 'edit'))
            ->toEndWith("/posts/{$post->getKey()}/edit");
        expect(Filament::getResourceUrl($post, 'view'))
            ->toEndWith("/posts/{$post->getKey()}");
        expect(Filament::getResourceUrl(Post::class, 'view', ['record' => $post]))
            ->toEndWith("/posts/{$post->getKey()}");
        expect(Filament::getResourceUrl(Post::class))
            ->toEndWith('/posts');
        expect(Filament::getResourceUrl($post))
            ->toEndWith('/posts');
    });
});

describe('authorization', function (): void {
    it('honors `getEditAuthorizationResponse()` overrides in resource and page authorization', function (): void {
        $resource = EditAuthorizationDepartmentResource::class;
        $page = EditDepartmentWithResponseAuthorization::class;
        app()->bind(DepartmentPolicy::class . '::update', static fn (): bool => true);
        $editable = Department::factory()->create(['name' => 'Editable']);
        $readOnly = Department::factory()->create(['name' => 'Read only']);

        expect($resource::getEditAuthorizationResponse($editable)->allowed())->toBeTrue()
            ->and($resource::canEdit($editable))->toBeTrue()
            ->and($resource::authorizeEdit($editable))->toBeNull()
            ->and($resource::getEditAuthorizationResponse($readOnly)->message())->toBe('Editing is disabled by the resource.')
            ->and($resource::canEdit($readOnly))->toBeFalse()
            ->and($resource::canDelete($readOnly))->toBeTrue();

        expect(fn () => $resource::authorizeEdit($readOnly))->toThrow(AuthorizationException::class, 'Editing is disabled by the resource.');

        livewire($page, ['record' => $readOnly->getKey()])->assertForbidden();

        expect(app($page)->getDefaultActionAuthorizationResponse(EditAction::make()->record($readOnly))->denied())->toBeTrue();

        app()->bind(DepartmentPolicy::class . '::update', static fn (): Response => Response::denyAsNotFound('Policy denial.'));

        expect($resource::getEditAuthorizationResponse($editable))
            ->denied()->toBeTrue()
            ->status()->toBe(404)
            ->message()->toBe('Policy denial.');
        expect($resource::canEdit($editable))->toBeFalse();
        expect(fn () => $resource::authorizeEdit($editable))->toThrow(AuthorizationException::class, 'Policy denial.');
    });

    it('denies an allowed authorization response if an overridden `can*()` method returns `false`', function (): void {
        $resource = new class extends PostResource
        {
            public static function canCreate(): bool
            {
                return false;
            }

            public static function canEdit(Model $record): bool
            {
                return parent::canEdit($record) && $record->is_published;
            }

            public static function canView(Model $record): bool
            {
                return parent::canView($record) && $record->is_published;
            }
        };

        $publishedPost = Post::factory()->create(['is_published' => true]);
        $unpublishedPost = Post::factory()->create(['is_published' => false]);

        expect($resource::getCreateAuthorizationResponse()->allowed())->toBeFalse();
        expect(fn () => $resource::authorizeCreate())->toThrow(AuthorizationException::class);

        expect($resource::getEditAuthorizationResponse($publishedPost)->allowed())->toBeTrue();
        expect($resource::canEdit($publishedPost))->toBeTrue();
        expect($resource::getEditAuthorizationResponse($unpublishedPost)->allowed())->toBeFalse();
        expect($resource::canEdit($unpublishedPost))->toBeFalse();
        expect(fn () => $resource::authorizeEdit($unpublishedPost))->toThrow(AuthorizationException::class);

        expect($resource::getViewAuthorizationResponse($publishedPost)->allowed())->toBeTrue();
        expect($resource::getViewAuthorizationResponse($unpublishedPost)->allowed())->toBeFalse();
        expect(fn () => $resource::authorizeView($unpublishedPost))->toThrow(AuthorizationException::class);
    });

    it('does not allow a denied authorization response if an overridden `can*()` method returns `true`', function (): void {
        app()->bind(TicketPolicy::class . '::update', fn (): Response => Response::denyAsNotFound());

        $resource = new class extends TicketResource
        {
            public static function canEdit(Model $record): bool
            {
                return true;
            }
        };

        expect($resource::getEditAuthorizationResponse(Ticket::factory()->create()))
            ->denied()->toBeTrue()
            ->status()->toBe(404);

        app()->bind(TicketPolicy::class . '::update', fn (): bool => true);
    });
});

class EditDepartmentWithResponseAuthorization extends EditDepartment
{
    protected static string $resource = EditAuthorizationDepartmentResource::class;
}
