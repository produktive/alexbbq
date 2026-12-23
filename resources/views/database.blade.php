<x-layouts::app title="Database">
    <section class="w-full">
        @include('partials.settings-heading')
        <x-pages::settings.layout heading="Database" subheading="Use trusted Alex.bbq files only. Both downloads include uploaded cook photos.">
            <div class="space-y-6">
                @if (session('status'))
                    <flux:text role="status">{{ session('status') }}</flux:text>
                @endif
                @if ($errors->any())
                    <flux:text role="alert" color="red">{{ $errors->first() }}</flux:text>
                @endif
                @foreach (['export' => 'Download database', 'export-cook' => 'Download a cook', 'import-cook' => 'Import a cook', 'restore' => 'Restore database'] as $operation => $label)
                    <form method="POST" action="{{ route('database.transfer') }}" enctype="multipart/form-data" class="space-y-4">
                        @csrf
                        <input type="hidden" name="operation" value="{{ $operation }}">
                        <flux:heading>{{ $label }}</flux:heading>
                        @switch($operation)
                            @case('export')
                                <flux:text>Private SQLite snapshot including accounts, password hashes and sessions. Store it securely.</flux:text>
                                @break
                            @case('export-cook')
                                <flux:select name="cook_id" required placeholder="Select a finished cook">
                                    @foreach ($cooks as $cook)
                                        <option value="{{ $cook->id }}">{{ $cook->title }} · {{ $cook->ended_at }}</option>
                                    @endforeach
                                </flux:select>
                                @break
                            @case('import-cook')
                                <flux:text>Add a copy under your account with its smoker, readings, notes and photos.</flux:text>
                                <flux:input type="file" name="backup" accept=".json" required label="Cook JSON" />
                                @break
                            @case('restore')
                                <flux:text>Replace all accounts and cooks, then sign in with a restored account. Both databases must have no active cook. A backup is saved in storage/app/database-backups.</flux:text>
                                <flux:input type="file" name="backup" accept=".sqlite" required label="SQLite backup" />
                                <flux:checkbox name="replace" value="1" required label="Replace all application data" />
                                @break
                        @endswitch
                        <flux:input type="password" name="current_password" label="Current password" autocomplete="current-password" required />
                        <flux:button type="submit" :variant="$operation === 'restore' ? 'danger' : 'primary'">{{ $label }}</flux:button>
                    </form>
                    @unless ($loop->last)
                        <flux:separator />
                    @endunless
                @endforeach
                <flux:text>PHP upload limit {{ ini_get('upload_max_filesize') }}, request limit {{ ini_get('post_max_size') }}. Use the command line for larger backups.</flux:text>
            </div>
        </x-pages::settings.layout>
    </section>
</x-layouts::app>
