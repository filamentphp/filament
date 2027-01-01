<?php

namespace App\Models {
    use Illuminate\Database\Eloquent\Collection;
    use Illuminate\Database\Eloquent\Model;
    use Illuminate\Database\Eloquent\Relations\HasMany;
    use Illuminate\Notifications\Notifiable;

    /**
     * @property int $id
     * @property string $name
     * @property string $email
     * @property bool $prefers_dark
     */
    class User extends \Illuminate\Foundation\Auth\User
    {
        use Notifiable;

        /** @return HasMany<Post, $this> */
        public function posts(): HasMany
        {
            return $this->hasMany(Post::class);
        }
    }

    /**
     * @property string $title
     * @property string $body
     * @property string $generation
     */
    class Post extends Model {}

    class Organization extends Model {}

    /**
     * @property string $name
     * @property string $status
     * @property int $owner_id
     * @property-read Collection<int, User> $members
     */
    class Project extends Model
    {
        /** @return HasMany<Task, $this> */
        public function tasks(): HasMany
        {
            return $this->hasMany(Task::class);
        }
    }

    /** @property int $refunded_amount */
    class Order extends Model {}

    class Task extends Model {}

    class Tag extends Model {}

    /**
     * @property string $name
     * @property string $description
     */
    class Role extends Model {}

    class Category extends Model {}

    class Comment extends Model {}

    class Course extends Model {}

    class Lesson extends Model {}

    /**
     * @property int $price
     * @property int $stock
     */
    class Product extends Model {}
}

namespace App\Ai\Agents {
    use Laravel\Ai\Concerns\RemembersConversations;
    use Laravel\Ai\Contracts\Agent;
    use Laravel\Ai\Contracts\Conversational;
    use Laravel\Ai\Promptable;

    class ProjectAssistant implements Agent, Conversational
    {
        use Promptable;
        use RemembersConversations;

        public function instructions(): string
        {
            return 'Answer questions about projects.';
        }
    }

    class EditingAssistant extends ProjectAssistant {}
}

namespace App\Ai\Tools {
    use Laravel\Ai\Contracts\Tool;

    interface ProjectSummary extends Tool {}
}

namespace App\Actions {
    use App\Models\Order;
    use App\Models\Product;
    use App\Models\User;

    interface RefundOrder
    {
        public function __invoke(Order $record, array $data, User $user): array;
    }

    interface CorrectProduct
    {
        public function __invoke(Product $record, array $data, User $user): void;
    }

    interface CorrectAddress
    {
        public function __invoke(Order $record, array $data, User $user): void;
    }
}

namespace App\Filament\Resources\Products {
    use Filament\Attribute;
    use Filament\Contracts\HasAttribute;

    enum ProductAttribute: string implements HasAttribute
    {
        case Price = 'price';
        case Stock = 'stock';

        public function getAttribute(): Attribute
        {
            return Attribute::make($this);
        }
    }
}

namespace App\Filament\Resources\Courses {
    use Filament\Resources\Resource;

    class CourseResource extends Resource {}
}

namespace App\Enums {
    use Filament\Attribute;
    use Filament\Contracts\HasAttribute;

    enum Status: string
    {
        case Draft = 'draft';
        case Reviewing = 'reviewing';
        case Published = 'published';
    }

    enum ProjectAttribute: string implements HasAttribute
    {
        case Name = 'name';
        case CreatedAt = 'created_at';

        public function getAttribute(): Attribute
        {
            return Attribute::make($this)->sortable();
        }
    }

    enum CountryAttribute: string implements HasAttribute
    {
        case Name = 'name';
        case Region = 'region';

        public function getAttribute(): Attribute
        {
            return Attribute::make($this);
        }
    }

    enum UserAttribute: string implements HasAttribute
    {
        case EmailVerifiedAt = 'email_verified_at';

        public function getAttribute(): Attribute
        {
            return Attribute::make($this);
        }
    }
}

namespace App\Data {
    class ContactData
    {
        public int $accountId;

        public int $id;

        public string $etag;

        public string $name;

        public string $email;
    }
}

namespace App\Services {
    use App\Data\ContactData;
    use LogicException;

    class ContactService
    {
        public function load(): ContactData
        {
            throw new LogicException('Application service required.');
        }

        public function save(array $data): void
        {
            throw new LogicException('Application service required.');
        }

        public function update(int $id, array $data, string $ifMatch): ContactData
        {
            throw new LogicException('Application service required.');
        }
    }
}

namespace App\Http\Middleware {
    use Inertia\Middleware;

    class HandleInertiaRequests extends Middleware {}
}

namespace Acme\Billing {
    use App\Models\Order;

    class InvoiceResource extends \Filament\Resources\Resource
    {
        protected ?string $model = Order::class;
    }
}

namespace Acme\Billing\Pages {
    use Filament\Page;

    class Revenue extends Page {}
}

namespace Acme\Billing\Forms {
    use Filament\Forms\Components\Field;

    class AmountInput extends Field
    {
        public function currency(string | \Closure $currency): static
        {
            return $this;
        }

        public function getType(): string
        {
            return 'acme-amount-input';
        }
    }
}
