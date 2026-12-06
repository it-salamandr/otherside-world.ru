<?php


require __DIR__ . '/vendor/autoload.php';

use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\Exception;

function sendEmailUsePHPMailer($email, $name, $title, $text, array $files = [])
{

    $mail = new PHPMailer(true);

    try {

        // SMTP
        $mail->isSMTP();
        $mail->Host = 'smtp.beget.com';
        $mail->SMTPAuth = true;
        $mail->Username = 'support@otherside-world.ru';
        $mail->Password = 'MN%Q5A9%LwEA';
        $mail->SMTPSecure = 'tls';
        $mail->Port = 2525;
        $mail->CharSet = 'UTF-8';


        // От кого
        $mail->setFrom(
            'support@otherside-world.ru',
            'Изнаночка Мира'
        );


        // Кому
        $mail->addAddress($email, $name);


        /*
         * Вложения
         */
        foreach ($files as $file) {

    if (
        isset($file['path']) &&
        file_exists($file['path'])
    ) {

        $mail->addAttachment(
            $file['path'],
            $file['name']
        );

    }

}


        // Контент
        $mail->isHTML(false);
        $mail->Subject = $title;
        $mail->Body = $text;


        $mail->send();

        return 'ok';


    } catch (Exception $e) {

        return $mail->ErrorInfo;

    }
}

?>