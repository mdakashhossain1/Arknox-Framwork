<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    {!! seo_meta(['title' => $title ?? 'Arknox + React App']) !!}
    @viteReactRefresh
    @vite(['resources/css/app.css', 'resources/js/app.jsx'])
</head>
<body>
    <div id="arknox-react-root" data-framework="Arknox Framework" data-php="{{ PHP_VERSION }}"></div>
</body>
</html>
