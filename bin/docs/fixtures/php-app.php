<?php

namespace App\Models {
    use Illuminate\Database\Eloquent\Model;
    use Illuminate\Database\Eloquent\Relations\HasMany;

    /**
     * @property string $name
     * @property string $email
     */
    class User extends \Illuminate\Foundation\Auth\User
    {
        use \Illuminate\Notifications\Notifiable;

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
     * @property-read \Illuminate\Database\Eloquent\Collection<int, User> $members
     */
    class Project extends Model {}

    /** @property int $refunded_amount */
    class Order extends Model {}

    class Task extends Model {}

    class Tag extends Model {}

    class Category extends Model {}

    class Comment extends Model {}

    /**
     * @property int $price
     * @property int $stock
     */
    class Product extends Model {}
}

namespace App\Filament\Resources\Orders {
    use Filament\Resources\Resource;

    class OrderResource extends Resource {}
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
    use App\Models\User;

    interface RefundOrder
    {
        public function __invoke(Order $record, array $data, User $user): array;
    }

    interface CorrectProduct
    {
        public function __invoke(\App\Models\Product $record, array $data, User $user): void;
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
    class InvoiceResource extends \Filament\Resources\Resource
    {
        protected ?string $model = \App\Models\Order::class;
    }
}

namespace Acme\Billing\Pages {
    class Revenue extends \Filament\Page {}
}

namespace Acme\Billing\Forms {
    class AmountInput extends \Filament\Forms\Components\Field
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
