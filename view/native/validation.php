<?php //>

logging('validation')->debug($controller->name(), mask_sensitive($form));
logging('validation')->debug($controller->name(), mask_sensitive($result));

$errors = [];

foreach ($result as $error) {
    $type = @$error['type'];

    $errors[] = [
        'name' => $error['name'],
        'message' => $controller->validation($error) ?: i18n("validation.{$type}", $type),
        'type' => $type,
    ];
}

$controller->response()->json(['type' => 'validation', 'errors' => $errors]);
