<?php
// 이 파일을 config.php 로 복사한 뒤 값을 채우세요.
// private 폴더는 반드시 www 폴더 "바깥"에 올립니다.
//
// 발송 계정은 평소 쓰는 메일이 아니라 새로 만든 전용 계정을 쓰세요.
// 비밀번호 칸에는 로그인 비밀번호 대신 메일 회사에서 발급한 앱 비밀번호를 넣습니다.
return [
    'shop' => '물결데이터',

    // 메일 회사가 서로 다른 두 곳을 넣어야 한쪽에 문제가 생겨도 문의가 남습니다.
    'mailboxes' => [
        [
            'name'     => '네이버',
            'host'     => 'smtp.naver.com',
            'port'     => 465,
            'security' => 'ssl',            // 465는 ssl, 587은 tls
            'user'     => '',               // 발송 전용 계정
            'password' => '',               // 앱 비밀번호
            'from'     => '',               // 보통 발송 전용 계정의 메일 주소
            'to'       => '',               // 문의를 받아 볼 메일 주소
        ],
        [
            'name'     => '카카오',
            'host'     => 'smtp.kakao.com',
            'port'     => 465,
            'security' => 'ssl',
            'user'     => '',
            'password' => '',
            'from'     => '',
            'to'       => '',
        ],
    ],
];
