@extends('errors::minimal')

@section('title', __('capell-frontend::errors.page_expired_title', [], \Capell\Frontend\Support\Error\ErrorPageLanguage::locale()))
@section('code', '419')
@section('message', __('capell-frontend::errors.page_expired_message', [], \Capell\Frontend\Support\Error\ErrorPageLanguage::locale()))
@section('headline', __('capell-frontend::errors.page_expired_headline', [], \Capell\Frontend\Support\Error\ErrorPageLanguage::locale()))
@section('description', __('capell-frontend::errors.page_expired_description', [], \Capell\Frontend\Support\Error\ErrorPageLanguage::locale()))
